<?php

namespace App\Console\Commands;

use App\Services\TaskGenerationService;
use App\Models\Project;
use Illuminate\Console\Command;
use Carbon\Carbon;

class GenerateTasksCommand extends Command
{
    protected $signature = 'tasks:generate
                            {--project= : Generate for specific project ID}
                            {--date= : Generate for specific date (Y-m-d)}
                            {--days=1 : Number of days ahead to generate}';

    protected $description = 'Generate cleaning tasks based on schedules';

    protected TaskGenerationService $taskService;

    public function __construct(TaskGenerationService $taskService)
    {
        parent::__construct();
        $this->taskService = $taskService;
    }

    public function handle(): int
    {
        $this->info('Starting task generation...');

        $projectId = $this->option('project');
        $dateOption = $this->option('date');
        $daysAhead = (int) $this->option('days');

        // Determine date range
        $startDate = $dateOption ? Carbon::parse($dateOption) : Carbon::today();
        $endDate = $startDate->copy()->addDays($daysAhead - 1);

        // Get projects
        $projects = $projectId
            ? Project::where('id', $projectId)->where('status', 'aktif')->get()
            : Project::where('status', 'aktif')->get();

        if ($projects->isEmpty()) {
            $this->error('No active projects found');
            return self::FAILURE;
        }

        $totalTasks = 0;

        foreach ($projects as $project) {
            $this->info("Generating tasks for project: {$project->name}");

            try {
                $result = $this->taskService->generateTasksForDateRange(
                    $project->id,
                    $startDate,
                    $endDate
                );

                $totalTasks += $result['total_tasks'];

                $this->info("  ✓ Generated {$result['total_tasks']} tasks across {$result['total_days']} days");

                foreach ($result['by_date'] as $date => $count) {
                    if ($count > 0) {
                        $this->line("    - {$date}: {$count} tasks");
                    }
                }
            } catch (\Exception $e) {
                $this->error("  ✗ Failed for project {$project->name}: {$e->getMessage()}");
            }
        }

        $this->info("Task generation completed. Total tasks created: {$totalTasks}");

        return self::SUCCESS;
    }
}
