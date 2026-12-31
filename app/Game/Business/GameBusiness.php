<?php

declare(strict_types=1);

namespace App\Game\Business;

use App\Auth\Entities\PlayerContext;
use App\Auth\Services\PlayerPrincipalService;
use App\Common\Enums\ErrorCode;
use App\Common\Support\PublicId;
use App\Game\Contracts\GameJudgeInterface;
use App\Game\Formats\GameFormat;
use App\Game\Models\Game;
use App\Game\Models\GamePlayer;
use App\Game\Repositories\GameRepository;
use App\Game\Services\GameJudgeFactory;
use App\Game\Services\GameUsageGuard;
use App\Game\Support\QuestionLimitResolver;
use App\Question\Models\Question;
use Illuminate\Database\Eloquent\Collection;
use support\Db;
use Throwable;

final class GameBusiness
{
    private readonly GameRepository $repository;
    private readonly GameJudgeInterface $judge;
    private readonly GameUsageGuard $usage;

    public function __construct(?GameRepository $repository = null, ?GameJudgeInterface $judge = null, ?GameUsageGuard $usage = null)
    {
        $this->repository = $repository ?? new GameRepository();
        $this->judge = $judge ?? GameJudgeFactory::make();
        $this->usage = $usage ?? new GameUsageGuard();
    }
    public function create(PlayerContext $context, string $questionPublicId, string $language, bool $riskConfirmed, ?int $roomId = null): array
    {
        $question = Question::with(['translations','points.translations','hints.translations','tags'])->where('public_id', $questionPublicId)->where('status', 'published')->whereIn('risk_level', ['safe','caution'])->first();
        if (!$question instanceof Question) {
            ErrorCode::QUESTION_NOT_FOUND->throw();
        }
        if ($question->risk_level === 'caution' && !$riskConfirmed) {
            ErrorCode::QUESTION_RISK_CONFIRMATION_REQUIRED->throw();
        }
        $translation = $question->translations->firstWhere('language', $language) ?? $question->translations->firstWhere('language', 'zh-CN');
        if (!$translation) {
            ErrorCode::QUESTION_TRANSLATION_INCOMPLETE->throw();
        }
        if ($roomId === null) {
            $existing = Game::query()
                ->where('question_id', $question->id)
                ->whereNull('room_id')
                ->whereIn('status', ['created', 'playing'])
                ->when(
                    $context->isUser(),
                    static fn ($query) => $query->where('user_id', $context->userId),
                    static fn ($query) => $query->whereNull('user_id')->where('anonymous_session_id', $context->anonymousSessionId),
                )
                ->orderByDesc('id')
                ->first();
            if ($existing instanceof Game) {
                return GameFormat::snapshot($this->repository->hydrated($existing));
            }
        }
        $snapshot = ['title' => $translation->title,'surface' => $translation->surface,'bottom' => $translation->bottom,'language' => $translation->language,'risk_level' => $question->risk_level,'risk_types' => array_values((array) $question->risk_types),'risk_note' => $question->risk_note,'tags' => $question->tags->map(static fn ($tag): array => ['id' => (int) $tag->id, 'name' => (string) $tag->name])->values()->all(),'points' => $question->points->map(fn ($p) => ['key' => 'point_'.$p->id,'content' => $p->translations->firstWhere('language', $translation->language)?->content ?? $p->translations->firstWhere('language', 'zh-CN')?->content,'required' => (bool)$p->is_required,'weight' => (int)$p->weight])->all(),'hints' => $question->hints->mapWithKeys(fn ($h) => [(int)$h->level => $h->translations->firstWhere('language', $translation->language)?->content ?? $h->translations->firstWhere('language', 'zh-CN')?->content])->all()];
        $game = new Game();
        $questionLimit = QuestionLimitResolver::resolve((int) $question->difficulty, $question->question_limit);
        $game->fill(['public_id' => PublicId::make(),'question_id' => $question->id,'anonymous_session_id' => $context->anonymousSessionId,'user_id' => $context->userId,'room_id' => $roomId,'status' => 'created','content_locale' => $translation->language,'difficulty' => $question->difficulty,'question_limit' => $questionLimit,'risk_confirmed' => $riskConfirmed,'question_snapshot' => $snapshot]);
        $game->save();
        if ($context->isUser()) {
            GamePlayer::query()->create(['game_id' => $game->id, 'user_id' => $context->userId, 'status' => 'playing', 'joined_at' => date('Y-m-d H:i:s')]);
        }
        return GameFormat::snapshot($this->repository->hydrated($game));
    }
    public function snapshot(PlayerContext $context, string $id): array
    {
        return GameFormat::snapshot($this->repository->hydrated($this->required($context, $id)));
    }

    /** @return array<string, mixed> */
    public function nextRandom(PlayerContext $context, string $id): array
    {
        $game = $this->required($context, $id);
        if ($game->room_id !== null || !in_array((string) $game->getAttribute('status'), ['solved', 'finished', 'abandoned'], true)) {
            ErrorCode::GAME_STATUS_INVALID->throw();
        }
        $question = Question::query()
            ->where('status', 'published')
            ->where('risk_level', 'safe')
            ->where('id', '!=', (int) $game->getAttribute('question_id'))
            ->inRandomOrder()
            ->first();
        if (!$question instanceof Question) {
            ErrorCode::QUESTION_NOT_FOUND->throw();
        }

        return $this->create($context, (string) $question->public_id, (string) $game->getAttribute('content_locale'), false);
    }

    /**
     * @param array{status?: string, page?: int, page_size?: int, continue_only?: bool} $query
     * @return array{items: array<int, array<string, mixed>>, stats: array<string, int>, pagination: array{page: int, page_size: int, total: int, total_pages: int}}
     */
    public function history(PlayerContext $context, array $query = []): array
    {
        $page = max(1, (int) ($query['page'] ?? 1));
        $pageSize = min(50, max(1, (int) ($query['page_size'] ?? 20)));
        $status = trim((string) ($query['status'] ?? ''));
        $continueOnly = filter_var($query['continue_only'] ?? false, FILTER_VALIDATE_BOOL);

        $baseQuery = Game::query()->with(['question', 'guess']);
        if ($context->isUser()) {
            $baseQuery->where(static function ($games) use ($context): void {
                $games
                    ->where('user_id', $context->userId)
                    ->orWhereHas('players', static fn ($players) => $players->where('user_id', $context->userId));
            });
        } else {
            $baseQuery->whereNull('room_id')->where('anonymous_session_id', $context->anonymousSessionId);
        }

        $statsQuery = clone $baseQuery;
        $statuses = $statsQuery->pluck('status')->map(static fn ($value): string => (string) $value)->all();
        $stats = [
            'played' => count($statuses),
            'solved' => count(array_filter($statuses, static fn ($value): bool => $value === 'solved')),
            'unfinished' => count(array_filter($statuses, static fn ($value): bool => in_array($value, ['created', 'playing'], true))),
            'total_questions' => 0,
            'total_duration_seconds' => 0,
        ];
        /** @var Collection<int, Game> $statGames */
        $statGames = $statsQuery->get(['id', 'status', 'question_count', 'started_at', 'finished_at', 'create_time', 'update_time']);
        foreach ($statGames as $statGame) {
            $stats['total_questions'] += (int) $statGame->question_count;
            $item = GameFormat::historyItem($statGame);
            $stats['total_duration_seconds'] += (int) $item['duration_seconds'];
        }

        $listQuery = Game::query()->with(['question', 'guess']);
        if ($context->isUser()) {
            $listQuery->where(static function ($games) use ($context): void {
                $games
                    ->where('user_id', $context->userId)
                    ->orWhereHas('players', static fn ($players) => $players->where('user_id', $context->userId));
            });
        } else {
            $listQuery->whereNull('room_id')->where('anonymous_session_id', $context->anonymousSessionId);
        }

        if ($continueOnly) {
            $listQuery->whereIn('status', ['created', 'playing']);
        } elseif ($status !== '' && $status !== 'all') {
            $listQuery->where('status', $status);
        }

        $total = (clone $listQuery)->count();
        /** @var Collection<int, Game> $games */
        $games = $listQuery->orderByDesc('id')->forPage($page, $pageSize)->get();

        $items = [];
        foreach ($games as $game) {
            $items[] = GameFormat::historyItem($game);
        }

        return [
            'items' => $items,
            'stats' => $stats,
            'pagination' => [
                'page' => $page,
                'page_size' => $pageSize,
                'total' => $total,
                'total_pages' => (int) ceil($total / $pageSize),
            ],
        ];
    }
    /** @return array{state: string, snapshot?: array<string, mixed>, code?: string} */
    public function judgementStatus(PlayerContext $context, string $id, string $target, string $kind): array
    {
        if (trim($target) === '' || strlen($target) > 128 || !in_array($kind, ['question', 'guess'], true)) {
            ErrorCode::PARAM_ERROR->throw();
        }
        $game = $this->required($context, $id);
        $audit = $this->repository->judgement($game, $target, 'turtle_' . $kind . '_judge_v1');
        // Judge success is logged before the transaction. Only a committed
        // answer/guess proves completion. Never send the internal audit payload.
        $committed = $kind === 'guess'
            ? $this->repository->duplicateGuess($game, $target)
            : $this->repository->duplicate($game, $target)?->getAttribute('type') === 'answer';
        if ($committed) {
            return ['state' => 'completed', 'snapshot' => GameFormat::snapshot($this->repository->hydrated($game))];
        }
        if (!$audit) {
            return ['state' => 'missing'];
        }
        $timeout = ErrorCode::AI_WORKFLOW_TIMEOUT->value;
        if ($audit->getAttribute('status') === 'failed') {
            $code = $audit->getAttribute('error_code') === $timeout ? $timeout : ErrorCode::AI_WORKFLOW_FAILED->value;
            return ['state' => 'failed', 'code' => $code];
        }
        $updated = strtotime((string) $audit->getAttribute('update_time'));
        if ($updated !== false && time() - $updated > 100) {
            return ['state' => 'failed', 'code' => $timeout];
        }
        return ['state' => 'processing'];
    }

    public function ask(PlayerContext $context, string $id, string $requestId, string $question): array
    {
        if (trim($question) === '' || mb_strlen($question) > 500 || trim($requestId) === '' || strlen($requestId) > 128) {
            ErrorCode::PARAM_ERROR->throw();
        }
        $game = $this->required($context, $id);
        if ($this->repository->duplicate($game, $requestId)) {
            return GameFormat::snapshot($this->repository->hydrated($game));
        }
        $this->assertCanAsk($game);
        return $this->usage->run(
            $context,
            $id,
            fn (): array => $this->askGuarded($context, $id, $requestId, $question),
        );
    }
    /** @return array<string, mixed> */
    private function askGuarded(PlayerContext $context, string $id, string $requestId, string $question): array
    {
        if (trim($question) === '' || mb_strlen($question) > 500) {
            ErrorCode::PARAM_ERROR->throw();
        }
        $game = $this->required($context, $id);
        if ($this->repository->duplicate($game, $requestId)) {
            return GameFormat::snapshot($this->repository->hydrated($game));
        }
        $this->assertCanAsk($game);
        $questionSnapshot = (array)$game->question_snapshot;
        $result = $this->runJudge($game, $requestId, 'turtle_question_judge_v1', fn () => $this->judge->judgeQuestion($questionSnapshot, $question));
        (new PlayerPrincipalService())->validate($context);
        $result['matched_point_keys'] = $this->validPointKeys($questionSnapshot, (array)$result['matched_point_keys']);

        return Db::transaction(function () use ($context, $id, $requestId, $question, $result) {
            $game = $this->required($context, $id, true);
            if ($this->repository->duplicate($game, $requestId)) {
                return GameFormat::snapshot($this->repository->hydrated($game));
            }
            $this->assertCanAsk($game);
            if (!in_array($result['answer'] ?? '', ['yes','no','irrelevant','partial'], true)) {
                ErrorCode::AI_INVALID_RESPONSE->throw();
            }
            $this->repository->message($game, $requestId.':q', 'player', 'question', $question, [], $context->userId);
            $this->repository->message($game, $requestId, 'host', 'answer', (string)$result['reply'], ['answer' => $result['answer']]);
            $this->repository->discover($game, (array)$result['matched_point_keys']);
            $game->update(['status' => 'playing','question_count' => (int)$game->question_count + 1,'started_at' => $game->started_at ?: date('Y-m-d H:i:s')]);
            return GameFormat::snapshot($this->repository->hydrated($game));
        });
    }
    public function hint(PlayerContext $context, string $id, string $requestId, int $level): array
    {
        return Db::transaction(function () use ($context, $id, $requestId, $level) {
            $game = $this->required($context, $id, true);
            if ($this->repository->duplicateHint($game, $requestId)) {
                return GameFormat::snapshot($this->repository->hydrated($game));
            }
            if (!in_array($game->status, ['created','playing'], true)) {
                ErrorCode::GAME_STATUS_INVALID->throw();
            }if ($level < 1 || $level > 3 || $game->hints()->where('level', $level)->exists()) {
                ErrorCode::GAME_HINT_UNAVAILABLE->throw();
            }$content = (string)(((array)$game->question_snapshot)['hints'][$level] ?? '');
            if ($content === '') {
                ErrorCode::GAME_HINT_UNAVAILABLE->throw();
            }$this->repository->hint($game, $level, $requestId);
            $this->repository->message($game, $requestId, 'host', 'hint', $content, ['level' => $level]);
            $game->update(['status' => 'playing','hint_count' => (int)$game->hint_count + 1,'started_at' => $game->started_at ?: date('Y-m-d H:i:s')]);
            return GameFormat::snapshot($this->repository->hydrated($game));
        });
    }
    public function guess(PlayerContext $context, string $id, string $requestId, string $guess): array
    {
        if (trim($guess) === '' || mb_strlen($guess) > 2000 || trim($requestId) === '' || strlen($requestId) > 128) {
            ErrorCode::PARAM_ERROR->throw();
        }
        $game = $this->required($context, $id);
        if ($this->repository->duplicateGuess($game, $requestId)) {
            return GameFormat::snapshot($this->repository->hydrated($game));
        }
        if (!in_array($game->status, ['created','playing'], true) || $game->guess()->exists()) {
            ErrorCode::GAME_STATUS_INVALID->throw();
        }
        return $this->usage->run(
            $context,
            $id,
            fn (): array => $this->guessGuarded($context, $id, $requestId, $guess),
        );
    }
    /** @return array<string, mixed> */
    private function guessGuarded(PlayerContext $context, string $id, string $requestId, string $guess): array
    {
        if (trim($guess) === '' || mb_strlen($guess) > 2000) {
            ErrorCode::PARAM_ERROR->throw();
        }
        $game = $this->required($context, $id);
        if ($this->repository->duplicateGuess($game, $requestId)) {
            return GameFormat::snapshot($this->repository->hydrated($game));
        }
        if (!in_array($game->status, ['created','playing'], true) || $game->guess()->exists()) {
            ErrorCode::GAME_STATUS_INVALID->throw();
        }
        $questionSnapshot = (array)$game->question_snapshot;
        $result = $this->runJudge($game, $requestId, 'turtle_guess_judge_v1', fn () => $this->judge->judgeGuess($questionSnapshot, $guess));
        (new PlayerPrincipalService())->validate($context);
        $result['matched_point_keys'] = $this->validPointKeys($questionSnapshot, (array)$result['matched_point_keys']);

        return Db::transaction(function () use ($context, $id, $requestId, $guess, $result) {
            $game = $this->required($context, $id, true);
            if ($this->repository->duplicateGuess($game, $requestId)) {
                return GameFormat::snapshot($this->repository->hydrated($game));
            }
            if (!in_array($game->status, ['created','playing'], true) || $game->guess()->exists()) {
                ErrorCode::GAME_STATUS_INVALID->throw();
            }
            if (!isset($result['is_solved'])) {
                ErrorCode::AI_INVALID_RESPONSE->throw();
            }
            $this->repository->guess($game, $requestId, $guess, $result);
            $this->repository->discover($game, (array)$result['matched_point_keys']);
            $this->repository->message($game, $requestId, 'player', 'guess', $guess, [], $context->userId);
            $this->repository->message($game, $requestId.':result', 'host', 'result', (string)($result['summary'] ?? ''), ['is_solved' => (bool)$result['is_solved']]);
            $game->update(['status' => $result['is_solved'] ? 'solved' : 'finished','finished_at' => date('Y-m-d H:i:s')]);
            GamePlayer::query()->where('game_id', $game->id)->update([
                'status' => $result['is_solved'] ? 'solved' : 'finished',
                'completed_at' => date('Y-m-d H:i:s'),
            ]);
            if ($game->room_id) {
                $game->room()->update(['status' => 'finished', 'finished_at' => date('Y-m-d H:i:s')]);
            }
            return GameFormat::snapshot($this->repository->hydrated($game));
        });
    }
    public function abandon(PlayerContext $context, string $id): array
    {
        $game = $this->required($context, $id);
        if ($game->room_id && (int) $game->room?->owner_user_id !== (int) $context->userId) {
            ErrorCode::ROOM_OWNER_REQUIRED->throw();
        }
        if (!in_array($game->getAttribute('status'), ['created','playing'], true)) {
            ErrorCode::GAME_STATUS_INVALID->throw();
        }$game->update(['status' => 'abandoned','finished_at' => date('Y-m-d H:i:s')]);
        GamePlayer::query()->where('game_id', $game->id)->update(['status' => 'abandoned', 'completed_at' => date('Y-m-d H:i:s')]);
        if ($game->room_id) {
            $game->room()->update(['status' => 'finished', 'finished_at' => date('Y-m-d H:i:s')]);
        }
        return GameFormat::snapshot($this->repository->hydrated($game));
    }
    private function required(PlayerContext $context, string $id, bool $lock = false): Game
    {
        return $this->repository->find($id, $context, $lock) ?? ErrorCode::GAME_NOT_FOUND->throw();
    }
    private function assertCanAsk(Game $game): void
    {
        if (!in_array($game->status, ['created','playing'], true)) {
            ErrorCode::GAME_STATUS_INVALID->throw();
        }
        if ($game->question_count >= $game->question_limit) {
            ErrorCode::GAME_QUESTION_LIMIT_REACHED->throw();
        }
    }
    /** @return array<string, mixed> */
    private function runJudge(Game $game, string $requestId, string $workflow, callable $callback): array
    {
        $audit = $this->repository->startAiRequest($game, $requestId, $workflow);
        $startedAt = microtime(true);
        try {
            $result = $callback();
            $latency = (int)((microtime(true) - $startedAt) * 1000);
            $safe = $workflow === 'turtle_question_judge_v1'
                ? ['answer' => $result['answer'] ?? null,'matched_point_keys' => $result['matched_point_keys'] ?? [],'safety_note' => $result['safety_note'] ?? '']
                : ['is_solved' => $result['is_solved'] ?? null,'matched_point_keys' => $result['matched_point_keys'] ?? [],'safety_note' => $result['safety_note'] ?? ''];
            $this->repository->finishAiRequest($audit, $latency, $safe);
            return $result;
        } catch (Throwable $exception) {
            $code = str_starts_with($exception->getMessage(), 'ai.') ? $exception->getMessage() : 'ai.workflow_failed';
            $this->repository->failAiRequest($audit, (int)((microtime(true) - $startedAt) * 1000), $code);
            $errorCode = ErrorCode::tryFrom($code) ?? ErrorCode::AI_WORKFLOW_FAILED;
            $errorCode->throw(previous: $exception);
        }
    }
    /**
     * @param array<string, mixed> $context
     * @param list<mixed> $candidateKeys
     * @return list<string>
     */
    private function validPointKeys(array $context, array $candidateKeys): array
    {
        $allowed = array_map('strval', array_column((array)($context['points'] ?? []), 'key'));
        return array_values(array_unique(array_intersect(array_map('strval', $candidateKeys), $allowed)));
    }
}
