<?php

namespace App\Console\Commands;

use App\Domain\Ai\AiClientData;
use App\Domain\Ai\AiCompanyControl;
use App\Domain\Ai\AiConnectionStore;
use App\Domain\Ai\AiKnowledge;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

#[Signature('ai:learn')]
#[Description('Keep the search index of the AI assistant up to date for the studios that use it')]
class LearnAiKnowledge extends Command
{
    /** Seconds for one run, and for one studio in it, so a large one does not hold up the others. */
    private const RUN = 25;

    private const STUDIO = 8;

    /** A studio that was looked at so recently waits for the next run. */
    private const RECENT_MINUTES = 10;

    public static function due(): bool
    {
        return AiConnectionStore::featureEnabled() && AiKnowledge::ready() && (self::studios()->exists() || self::left()->exists());
    }

    public function handle(AiKnowledge $knowledge, AiCompanyControl $control, AiClientData $choice): int
    {
        if (! AiKnowledge::ready()) {
            return self::SUCCESS;
        }
        $until = microtime(true) + self::RUN;
        foreach (self::left()->limit(5)->pluck('tenant_id') as $tenantId) {
            $knowledge->forget((int) $tenantId);
        }
        $studios = self::studios()->orderBy('sync.caught_up_at')->limit(500)->get(['sync.tenant_id', 'sync.asked_at', 'tenant.status'])->all();
        while ($studios !== [] && ($left = $until - microtime(true)) > 0) {
            $studio = array_shift($studios);
            $tenantId = (int) $studio->tenant_id;
            try {
                if ($studio->status !== 'active' || $studio->asked_at === null || $studio->asked_at < now()->subDays(AiKnowledge::KEPT_DAYS)->format('Y-m-d H:i:s')
                    || ! $control->enabled($tenantId) || ! $choice->looksUp($tenantId)) {
                    $knowledge->forget($tenantId);

                    continue;
                }
                $complete = $knowledge->catchUp($tenantId, min(self::STUDIO, $left));
                if ($complete === true) {
                    $knowledge->tidy($tenantId);
                } elseif ($complete === false) {
                    // A large one goes on when all the others had their turn.
                    $studios[] = $studio;
                }
            } catch (Throwable $e) {
                // One studio with a problem does not keep the others waiting.
                report($e);
            }
        }

        return self::SUCCESS;
    }

    private static function studios(): Builder
    {
        return DB::table('ai_knowledge_sync as sync')->join('tenants as tenant', 'tenant.id', '=', 'sync.tenant_id')
            ->where(fn (Builder $due) => $due->whereNull('sync.caught_up_at')->orWhere('sync.caught_up_at', '<', now()->subMinutes(self::RECENT_MINUTES)));
    }

    /** What is still there of studios that were forgotten in a hurry. */
    private static function left(): Builder
    {
        $rows = fn (string $table): Builder => DB::table($table)->select('tenant_id')->distinct();

        return DB::query()->fromSub($rows('ai_knowledge')->union($rows('ai_knowledge_words')), 'known')
            ->whereNotExists(fn (Builder $sync) => $sync->selectRaw('1')->from('ai_knowledge_sync as sync')->whereColumn('sync.tenant_id', 'known.tenant_id'))->select('known.tenant_id');
    }
}
