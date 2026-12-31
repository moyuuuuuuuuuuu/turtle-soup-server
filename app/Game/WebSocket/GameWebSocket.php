<?php

declare(strict_types=1);

namespace App\Game\WebSocket;

use App\Auth\Entities\PlayerContext;
use App\Auth\Models\User;
use App\Auth\Services\PlayerPrincipalService;
use App\Common\Enums\ErrorCode;
use App\Common\Services\RequestLimiter;
use App\Common\Support\ClientIp;
use App\Game\Business\GameBusiness;
use App\Game\Formats\WebSocketErrorFormat;
use App\Room\Business\RoomBusiness;
use App\Room\Repositories\RoomRepository;
use Fiber;
use Throwable;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Request;
use Workerman\Timer;

final class GameWebSocket
{
    /** @var array<string, array<int, TcpConnection>> */
    private static array $roomConnections = [];
    /** @var array<int, array<string, string>> */
    private static array $connectionRooms = [];
    /** @var array<int, PlayerContext> */
    private static array $connectionContexts = [];
    /** @var array<int, string> */
    private static array $connectionIps = [];
    /** @var array<string, true> */
    private array $pending = [];

    public function __construct(private readonly ?RequestLimiter $limiter = null)
    {
    }

    public function onWebSocketConnect(TcpConnection $connection, Request $request): void
    {
        self::$connectionIps[$connection->id] = ClientIp::resolve(
            $connection->getRemoteIp(),
            (string) $request->header('x-forwarded-for', ''),
        );
    }

    public function onConnect(TcpConnection $connection): void
    {
        $connection->maxPackageSize = 32768;
        self::$connectionRooms[$connection->id] = [];
        self::$connectionIps[$connection->id] = ClientIp::resolve($connection->getRemoteIp());
    }

    public function onClose(TcpConnection $connection): void
    {
        $rooms = array_values(self::$connectionRooms[$connection->id] ?? []);
        $context = self::$connectionContexts[$connection->id] ?? null;
        foreach ($rooms as $roomId) {
            unset(self::$roomConnections[$roomId][$connection->id]);
            if (self::$roomConnections[$roomId] === []) {
                unset(self::$roomConnections[$roomId]);
            }
        }
        unset(self::$connectionRooms[$connection->id]);
        unset(self::$connectionContexts[$connection->id]);
        unset(self::$connectionIps[$connection->id]);
        if ($context?->isUser() && $rooms !== []) {
            Timer::add(45, function () use ($context, $rooms): void {
                foreach ($rooms as $roomId) {
                    if ($this->isUserOnline($roomId, (int) $context->userId)) {
                        continue;
                    }
                    try {
                        (new RoomBusiness())->leave($context, $roomId);
                        $this->broadcastRoomSnapshots($roomId, 'offline-timeout');
                    } catch (Throwable) {
                    }
                }
            }, [], false);
        }
    }

    private function isUserOnline(string $roomId, int $userId): bool
    {
        foreach (self::$roomConnections[$roomId] ?? [] as $connection) {
            $context = self::$connectionContexts[$connection->id] ?? null;
            if ($context instanceof PlayerContext
                && $context->isUser()
                && (int) $context->userId === $userId) {
                return true;
            }
        }

        return false;
    }

    public function onMessage(TcpConnection $connection, string $raw): void
    {
        $requestId = '';
        try {
            if (strlen($raw) > 16384) {
                ErrorCode::PARAM_ERROR->throw();
            }
            $message = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            $event = (string) ($message['event'] ?? '');
            $requestId = (string) ($message['request_id'] ?? '');
            $payload = (array) ($message['data'] ?? []);
            if (($requestId === '' && $event !== 'v1.ping') || strlen($requestId) > 128) {
                throw new \InvalidArgumentException('request.param_missing');
            }
            ($this->limiter ?? new RequestLimiter())->consume('websocket:messages', self::$connectionIps[$connection->id] ?? 'unknown', 180, 60);
            if ($event === 'v1.auth') {
                $context = (new PlayerPrincipalService())->authenticate((string) ($payload['token'] ?? ''))->withSourceIp(
                    self::$connectionIps[$connection->id] ?? 'unknown',
                );
                foreach (array_values(self::$connectionRooms[$connection->id] ?? []) as $roomId) {
                    $this->detach($connection, $roomId);
                }
                self::$connectionContexts[$connection->id] = $context;
                $this->send($connection, 'v1.authenticated', $requestId, ['identity' => $context->isUser() ? 'user' : 'anonymous']);

                return;
            }
            if ($event === 'v1.ping') {
                $context = $this->context($connection);
                if ($context->isUser()) {
                    foreach (array_values(self::$connectionRooms[$connection->id] ?? []) as $roomId) {
                        try {
                            (new RoomBusiness())->touch($context, $roomId);
                        } catch (Throwable) {
                        }
                    }
                }
                $this->send($connection, 'v1.pong', $requestId, []);

                return;
            }
            $context = $this->context($connection);
            if (str_starts_with($event, 'v1.room.')) {
                $this->handleRoom($connection, $context, $event, $requestId, $payload);

                return;
            }
            if (in_array($event, ['v1.game.question', 'v1.game.guess'], true)) {
                // Re-sending the same frame must not complete the original promise
                // early with system.busy. A new authentication has its own context.
                $key = spl_object_id($context) . ':' . $requestId;
                if (isset($this->pending[$key])) {
                    return;
                }
                $this->pending[$key] = true;
                (new Fiber(function () use ($connection, $context, $event, $requestId, $payload, $key): void {
                    try {
                        $this->handleGame($connection, $context, $event, $requestId, $payload);
                    } catch (Throwable $exception) {
                        if ((self::$connectionContexts[$connection->id] ?? null) === $context) {
                            $this->send($connection, 'v1.game.error', $requestId, WebSocketErrorFormat::format($exception));
                        }
                    } finally {
                        unset($this->pending[$key]);
                    }
                }))->start();

                return;
            }
            $this->handleGame($connection, $context, $event, $requestId, $payload);
        } catch (Throwable $exception) {
            $this->send($connection, 'v1.game.error', $requestId, WebSocketErrorFormat::format($exception));
        }
    }

    /** @param array<string, mixed> $payload */
    private function handleGame(TcpConnection $connection, PlayerContext $context, string $event, string $requestId, array $payload): void
    {
        $business = new GameBusiness();
        $gameId = (string) ($payload['game_id'] ?? '');
        if ($event === 'v1.game.request.status') {
            $result = $business->judgementStatus(
                $context,
                $gameId,
                (string) ($payload['target_request_id'] ?? ''),
                (string) ($payload['kind'] ?? ''),
            );
            $this->send($connection, 'v1.game.request.result', $requestId, $result);

            return;
        }
        if ($event === 'v1.game.next') {
            $current = $business->snapshot($context, $gameId);
            $roomId = (string) ($current['room_id'] ?? '');
            if ($roomId !== '') {
                $result = (new RoomBusiness())->nextRandom($context, $roomId);
                $next = [
                    'room_id' => $roomId,
                    'question_id' => (string) ($result['question_id'] ?? ''),
                    'game_id' => (string) ($result['game_id'] ?? ''),
                ];
                $this->broadcast($roomId, 'v1.game.next.started', $requestId, $next);
                $this->broadcastRoomSnapshots($roomId, $requestId);
            } else {
                $result = $business->nextRandom($context, $gameId);
                $this->send($connection, 'v1.game.next.started', $requestId, [
                    'room_id' => '',
                    'question_id' => (string) ($result['question_id'] ?? ''),
                    'game_id' => (string) ($result['id'] ?? ''),
                ]);
            }

            return;
        }
        $result = match ($event) {
            'v1.game.join' => $business->snapshot($context, $gameId),
            'v1.game.question' => $business->ask($context, $gameId, $requestId, (string) ($payload['question'] ?? '')),
            'v1.game.hint' => $business->hint($context, $gameId, $requestId, (int) ($payload['level'] ?? 0)),
            'v1.game.guess' => $business->guess($context, $gameId, $requestId, (string) ($payload['guess'] ?? '')),
            'v1.game.abandon' => $business->abandon($context, $gameId),
            default => throw new \InvalidArgumentException('request.param_error'),
        };
        $out = match ($event) {
            'v1.game.question' => 'v1.game.answer',
            'v1.game.guess' => ($result['status'] ?? '') === 'solved' ? 'v1.game.solved' : 'v1.game.finished',
            'v1.game.abandon' => 'v1.game.finished',
            default => 'v1.game.snapshot',
        };
        $roomId = (string) ($result['room_id'] ?? '');
        // The requester may have disconnected or authenticated as someone else
        // while the judge was running. Other valid subscribers still get the result.
        if ((self::$connectionContexts[$connection->id] ?? null) !== $context) {
            if ($roomId !== '') {
                $this->broadcast($roomId, $out, $requestId, $result, $connection->id);
            }

            return;
        }
        if ($roomId !== '') {
            $this->attach($connection, $roomId);
            $business = new RoomBusiness();
            $business->touch($context, $roomId);
            $this->broadcast($roomId, $out, $requestId, $result);
        } else {
            $this->send($connection, $out, $requestId, $result);
        }
    }

    /** @param array<string, mixed> $payload */
    private function handleRoom(TcpConnection $connection, PlayerContext $context, string $event, string $requestId, array $payload): void
    {
        $business = new RoomBusiness();
        $roomId = (string) ($payload['room_id'] ?? '');
        if ($event === 'v1.room.join') {
            $result = $business->snapshot($context, $roomId);
            $this->attach($connection, $roomId);
            $this->send($connection, 'v1.room.snapshot', $requestId, $result);
            $this->broadcastRoomSnapshots($roomId, $requestId);

            return;
        }
        $business->snapshot($context, $roomId);
        $business->touch($context, $roomId);
        if (in_array($event, ['v1.room.typing.start', 'v1.room.typing.stop'], true)) {
            $user = User::query()->find($context->userId);
            $this->broadcast($roomId, 'v1.room.member.typing', $requestId, [
                'room_id' => $roomId,
                'user_id' => $context->userId,
                'username' => $user instanceof User ? $user->username : '玩家',
                'is_typing' => $event === 'v1.room.typing.start',
                'expires_in_ms' => 4000,
            ], $connection->id);

            return;
        }
        if ($event === 'v1.room.clue.sync') {
            $clues = $this->normalizeClues($payload['clues'] ?? null);
            $user = User::query()->find($context->userId);
            $this->broadcast($roomId, 'v1.room.clue.sync', $requestId, [
                'room_id' => $roomId,
                'clues' => $clues,
                'user_id' => $context->userId,
                'username' => $user instanceof User ? $user->username : '玩家',
            ], $connection->id);

            return;
        }
        if ($event === 'v1.room.leave') {
            $user = User::query()->find($context->userId);
            $reason = (string) ($payload['reason'] ?? 'manual');
            if (!in_array($reason, ['manual', 'switch_question'], true)) {
                throw new \InvalidArgumentException('request.param_error');
            }
            $business->leave($context, $roomId);
            $this->send($connection, 'v1.room.left', $requestId, ['room_id' => $roomId]);
            $this->detach($connection, $roomId);
            $this->broadcast($roomId, 'v1.room.member.left', $requestId, [
                'room_id' => $roomId,
                'user_id' => $context->userId,
                'username' => $user instanceof User ? $user->username : '玩家',
                'reason' => $reason,
            ]);
            $this->broadcastRoomSnapshots($roomId, $requestId);

            return;
        }
        if ($event === 'v1.room.member.mute') {
            $business->mute($context, $roomId, (int) ($payload['user_id'] ?? 0), (bool) ($payload['muted'] ?? true));
            $this->broadcastRoomSnapshots($roomId, $requestId);

            return;
        }
        if ($event === 'v1.room.member.kick') {
            $targetUserId = (int) ($payload['user_id'] ?? 0);
            $business->kick($context, $roomId, $targetUserId);
            $this->broadcast($roomId, 'v1.room.member.kicked', $requestId, [
                'room_id' => $roomId,
                'user_id' => $targetUserId,
            ]);
            $this->detachUser($roomId, $targetUserId);
            $this->broadcastRoomSnapshots($roomId, $requestId);

            return;
        }
        if ($event === 'v1.room.visibility.update') {
            $business->updateVisibility($context, $roomId, (string) ($payload['visibility'] ?? ''));
            $this->broadcastRoomSnapshots($roomId, $requestId);

            return;
        }
        if ($event === 'v1.room.next.sync') {
            $result = $business->snapshot($context, $roomId);
            if (($result['is_owner'] ?? false) !== true) {
                ErrorCode::ROOM_OWNER_REQUIRED->throw();
            }
            if (($result['status'] ?? '') !== 'playing' || empty($result['game_id'])) {
                ErrorCode::ROOM_STATUS_INVALID->throw();
            }
            $this->broadcast($roomId, 'v1.room.next.started', $requestId, [
                'room_id' => $roomId,
                'question_id' => (string) ($result['question_id'] ?? ''),
                'game_id' => (string) ($result['game_id'] ?? ''),
            ]);
            $this->broadcastRoomSnapshots($roomId, $requestId);

            return;
        }
        if ($event === 'v1.room.next') {
            $result = $business->nextRandom($context, $roomId);
            $this->broadcast($roomId, 'v1.room.next.started', $requestId, [
                'room_id' => $roomId,
                'question_id' => (string) ($result['question_id'] ?? ''),
                'game_id' => (string) ($result['game_id'] ?? ''),
            ]);
            $this->broadcastRoomSnapshots($roomId, $requestId);

            return;
        }
        match ($event) {
            'v1.room.chat' => $business->chat($context, $roomId, $requestId, (string) ($payload['content'] ?? '')),
            'v1.room.ready' => $business->ready($context, $roomId, (bool) ($payload['ready'] ?? true)),
            'v1.room.start' => $business->start($context, $roomId),
            default => throw new \InvalidArgumentException('request.param_error'),
        };
        $this->broadcastRoomSnapshots($roomId, $requestId);
    }

    /** @return array<int, string> */
    private function normalizeClues(mixed $raw): array
    {
        if (!is_array($raw) || count($raw) > 50) {
            throw new \InvalidArgumentException('request.param_error');
        }
        $clues = [];
        foreach ($raw as $clue) {
            if (!is_string($clue)) {
                throw new \InvalidArgumentException('request.param_error');
            }
            $clue = trim($clue);
            if ($clue === '' || mb_strlen($clue) > 200) {
                throw new \InvalidArgumentException('request.param_error');
            }
            $clues[] = $clue;
        }

        return $clues;
    }

    private function attach(TcpConnection $connection, string $roomId): void
    {
        self::$roomConnections[$roomId][$connection->id] = $connection;
        self::$connectionRooms[$connection->id][$roomId] = $roomId;
    }

    private function detach(TcpConnection $connection, string $roomId): void
    {
        unset(self::$roomConnections[$roomId][$connection->id], self::$connectionRooms[$connection->id][$roomId]);
        if ((self::$roomConnections[$roomId] ?? []) === []) {
            unset(self::$roomConnections[$roomId]);
        }
    }

    private function detachUser(string $roomId, int $userId): void
    {
        foreach (self::$roomConnections[$roomId] ?? [] as $connection) {
            $context = self::$connectionContexts[$connection->id] ?? null;
            if ($context instanceof PlayerContext
                && $context->isUser()
                && (int) $context->userId === $userId) {
                $this->detach($connection, $roomId);
            }
        }
    }

    private function broadcastRoomSnapshots(string $roomId, string $requestId): void
    {
        foreach (self::$roomConnections[$roomId] ?? [] as $connection) {
            try {
                $context = $this->context($connection);
                $snapshot = (new RoomBusiness())->snapshot($context, $roomId);
                $this->send($connection, 'v1.room.snapshot', $requestId, $snapshot);
            } catch (Throwable) {
                $this->detach($connection, $roomId);
            }
        }
    }

    /** @param array<string, mixed> $data */
    private function broadcast(string $roomId, string $event, string $requestId, array $data, ?int $excludeConnectionId = null): void
    {
        foreach (self::$roomConnections[$roomId] ?? [] as $connection) {
            try {
                $context = $this->context($connection);
                $repository = new RoomRepository();
                $room = $repository->find($roomId);
                if (!$context->isUser() || $room === null || $room->status === 'closed'
                    || $repository->member($room, (int) $context->userId) === null) {
                    $this->detach($connection, $roomId);
                    continue;
                }
            } catch (Throwable) {
                $this->detach($connection, $roomId);
                continue;
            }
            if ($excludeConnectionId !== null && $connection->id === $excludeConnectionId) {
                continue;
            }
            $this->send($connection, $event, $requestId, $data);
        }
    }

    private function context(TcpConnection $connection): PlayerContext
    {
        $context = self::$connectionContexts[$connection->id] ?? null;
        if (!$context instanceof PlayerContext) {
            throw new \RuntimeException('auth.anonymous_invalid');
        }
        (new PlayerPrincipalService())->validate($context);

        return $context;
    }

    /** @param array<string, mixed> $data */
    private function send(TcpConnection $connection, string $event, string $requestId, array $data): void
    {
        $connection->send(json_encode([
            'event' => $event,
            'request_id' => $requestId,
            'data' => $data,
            'timestamp' => time(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
