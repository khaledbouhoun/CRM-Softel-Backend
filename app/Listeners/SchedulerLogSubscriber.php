<?php

namespace App\Listeners;

use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Log;

/**
 * Writes one line per scheduled-task lifecycle event to the "scheduler" log channel
 * (daily files, limited retention). Only the task name, timing and exception
 * class/message are logged: never command output or request data.
 */
class SchedulerLogSubscriber
{
    public function starting(ScheduledTaskStarting $event): void
    {
        Log::channel('scheduler')->info('Task started', ['task' => $this->name($event->task)]);
    }

    public function finished(ScheduledTaskFinished $event): void
    {
        $context = [
            'task' => $this->name($event->task),
            'duration_s' => sprintf('%.3f', $event->runtime),
            'exit_code' => $event->task->exitCode,
        ];

        $event->task->exitCode === 0 || $event->task->exitCode === null
            ? Log::channel('scheduler')->info('Task completed', $context)
            : Log::channel('scheduler')->error('Task exited with an error code', $context);
    }

    public function failed(ScheduledTaskFailed $event): void
    {
        Log::channel('scheduler')->error('Task failed', [
            'task' => $this->name($event->task),
            'exception' => $event->exception::class,
            'message' => $event->exception->getMessage(),
        ]);
    }

    public function skipped(ScheduledTaskSkipped $event): void
    {
        Log::channel('scheduler')->warning('Task skipped (previous run still holds the lock)', ['task' => $this->name($event->task)]);
    }

    /** @return array<class-string, string> */
    public function subscribe(Dispatcher $events): array
    {
        return [
            ScheduledTaskStarting::class => 'starting',
            ScheduledTaskFinished::class => 'finished',
            ScheduledTaskFailed::class => 'failed',
            ScheduledTaskSkipped::class => 'skipped',
        ];
    }

    private function name(ScheduledEvent $task): string
    {
        // "'/path/to/php' 'artisan' crm:release-expired-holds" -> "crm:release-expired-holds"
        return trim(preg_replace("/^.*'artisan'\s*/", '', (string) $task->command) ?: (string) $task->description);
    }
}
