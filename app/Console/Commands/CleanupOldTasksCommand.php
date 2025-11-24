<?php

namespace App\Console\Commands;

use App\Models\CleaningTask;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Carbon\Carbon;

class CleanupOldTasksCommand extends Command
{
    protected $signature = 'tasks:cleanup
                            {--days=180 : Delete tasks older than X days}
                            {--dry-run : Preview without deleting}';

    protected $description = 'Cleanup old completed tasks and their photos';

    public function handle(): int
    {
        $daysOld = (int) $this->option('days');
        $dryRun = $this->option('dry-run');

        $cutoffDate = Carbon::now()->subDays($daysOld);

        $this->info("Looking for tasks completed before: {$cutoffDate->format('Y-m-d')}");

        // Get old tasks
        $oldTasks = CleaningTask::where('status', 'completed')
            ->where('completed_at', '<', $cutoffDate)
            ->with(['workSessions.photos'])
            ->get();

        if ($oldTasks->isEmpty()) {
            $this->info('No old tasks found to cleanup');
            return self::SUCCESS;
        }

        $this->info("Found {$oldTasks->count()} old tasks");

        if ($dryRun) {
            $this->warn('DRY RUN MODE - No data will be deleted');

            foreach ($oldTasks as $task) {
                $photoCount = $task->workSessions->sum(function ($session) {
                    return $session->photos->count();
                });
                $this->line("Task ID {$task->id}: {$photoCount} photos");
            }

            return self::SUCCESS;
        }

        if (!$this->confirm('Do you want to proceed with deletion?')) {
            $this->info('Cleanup cancelled');
            return self::SUCCESS;
        }

        $deletedTasks = 0;
        $deletedPhotos = 0;
        $freedSpace = 0;

        DB::beginTransaction();

        try {
            foreach ($oldTasks as $task) {
                foreach ($task->workSessions as $session) {
                    foreach ($session->photos as $photo) {
                        // Delete physical file
                        if (Storage::disk('local')->exists($photo->file_path)) {
                            $freedSpace += $photo->file_size;
                            Storage::disk('local')->delete($photo->file_path);
                        }
                        $deletedPhotos++;
                    }
                }

                // Delete task (cascade will delete sessions and photos records)
                $task->delete();
                $deletedTasks++;
            }

            DB::commit();

            $freedSpaceMB = round($freedSpace / 1024 / 1024, 2);

            $this->info("Cleanup completed:");
            $this->info("  - Tasks deleted: {$deletedTasks}");
            $this->info("  - Photos deleted: {$deletedPhotos}");
            $this->info("  - Space freed: {$freedSpaceMB} MB");

            return self::SUCCESS;
        } catch (\Exception $e) {
            DB::rollBack();

            $this->error("Cleanup failed: {$e->getMessage()}");
            return self::FAILURE;
        }
    }
}
