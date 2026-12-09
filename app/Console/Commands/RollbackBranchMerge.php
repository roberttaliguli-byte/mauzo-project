<?php

namespace App\Console\Commands;

use App\Services\MergeService;
use Illuminate\Console\Command;

/**
 * Controlled rollback of a completed business merge.
 * Usage: php artisan branch-merge:rollback {requestId}
 * Moves converted branches and their records back to the secondary company.
 * Run only while no new transactions were recorded under the merged company
 * for the converted branches, or after reviewing their impact.
 */
class RollbackBranchMerge extends Command
{
    protected $signature = 'branch-merge:rollback {requestId : Completed merge request id}';

    protected $description = 'Roll back a completed Unganisha Biashara merge (restore secondary company)';

    public function handle(MergeService $service): int
    {
        $id = (int) $this->argument('requestId');

        try {
            $request = $service->rollback($id);
        } catch (\App\Exceptions\MergeException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        $this->info("Merge request #{$id} rolled back. Branches restored to company #{$request->secondary_company_id}; status={$request->status}.");

        return self::SUCCESS;
    }
}
