<?php

use Illuminate\Support\Facades\Route;

Route::prefix('api')->group(function () {
    // Dashboard Routes...
    Route::get('/stats', 'DashboardStatsController@index')->name('horizon.stats.index');

    // Workload Routes...
    Route::get('/workload', 'WorkloadController@index')->name('horizon.workload.index');

    // Queue Flow Routes...
    Route::get('/flow', 'QueueFlowController@index')->name('horizonxflow.flow.index');
    Route::get('/flow/summary', 'QueueFlowController@summary')->name('horizonxflow.flow.summary');
    Route::get('/flow/graph', 'QueueFlowController@graph')->name('horizonxflow.flow.graph');
    Route::get('/flow/queues', 'QueueFlowController@queues')->name('horizonxflow.flow.queues');
    Route::get('/flow/queue-jobs', 'QueueFlowController@queueJobs')->name('horizonxflow.flow.queue-jobs');
    Route::get('/flow/events', 'QueueFlowController@events')->name('horizonxflow.flow.events');
    Route::get('/flow/incidents', 'IncidentController@index')->name('horizonxflow.flow.incidents');
    Route::post('/flow/queues/pause', 'QueueControlController@pause')->name('horizonxflow.flow.queues.pause');
    Route::post('/flow/queues/resume', 'QueueControlController@resume')->name('horizonxflow.flow.queues.resume');

    // Run Control Routes...
    Route::get('/flow/runs', 'RunControlController@index')->name('horizonxflow.flow.runs.index');
    Route::post('/flow/runs/cancel', 'RunControlController@store')->name('horizonxflow.flow.runs.cancel');
    Route::post('/flow/runs/release', 'RunControlController@release')->name('horizonxflow.flow.runs.release');
    Route::get('/flow/pauses', 'RunControlController@paused')->name('horizonxflow.flow.pauses.index');
    Route::post('/flow/pauses', 'RunControlController@pause')->name('horizonxflow.flow.pauses.pause');
    Route::post('/flow/pauses/resume', 'RunControlController@resume')->name('horizonxflow.flow.pauses.resume');
    Route::post('/flow/pauses/remove', 'RunControlController@remove')->name('horizonxflow.flow.pauses.remove');

    // Master Supervisor Routes...
    Route::get('/masters', 'MasterSupervisorController@index')->name('horizon.masters.index');
    Route::post('/masters/pause', 'SupervisorControlController@pauseMasters')->name('horizonxflow.masters.pause');
    Route::post('/masters/continue', 'SupervisorControlController@continueMasters')->name('horizonxflow.masters.continue');
    Route::post('/supervisors/{name}/pause', 'SupervisorControlController@pauseSupervisor')->name('horizonxflow.supervisors.pause');
    Route::post('/supervisors/{name}/continue', 'SupervisorControlController@continueSupervisor')->name('horizonxflow.supervisors.continue');

    // Monitoring Routes...
    Route::get('/monitoring', 'MonitoringController@index')->name('horizon.monitoring.index');
    Route::post('/monitoring', 'MonitoringController@store')->name('horizon.monitoring.store');
    Route::get('/monitoring/{tag}', 'MonitoringController@paginate')->name('horizon.monitoring-tag.paginate');
    Route::delete('/monitoring/{tag}', 'MonitoringController@destroy')
        ->name('horizon.monitoring-tag.destroy')
        ->where('tag', '.*');

    // Job Metric Routes...
    Route::get('/metrics/jobs', 'JobMetricsController@index')->name('horizon.jobs-metrics.index');
    Route::get('/metrics/jobs/{id}', 'JobMetricsController@show')->name('horizon.jobs-metrics.show');

    // Queue Metric Routes...
    Route::get('/metrics/queues', 'QueueMetricsController@index')->name('horizon.queues-metrics.index');
    Route::get('/metrics/queues/{id}', 'QueueMetricsController@show')->name('horizon.queues-metrics.show');

    // Batches Routes...
    Route::get('/batches', 'BatchesController@index')->name('horizon.jobs-batches.index');
    Route::get('/batches/{id}', 'BatchesController@show')->name('horizon.jobs-batches.show');
    Route::post('/batches/retry/{id}', 'BatchesController@retry')->name('horizon.jobs-batches.retry');

    // Job Routes...
    Route::get('/jobs/pending', 'PendingJobsController@index')->name('horizon.pending-jobs.index');
    Route::get('/jobs/completed', 'CompletedJobsController@index')->name('horizon.completed-jobs.index');
    Route::get('/jobs/silenced', 'SilencedJobsController@index')->name('horizon.silenced-jobs.index');
    Route::get('/jobs/failed', 'FailedJobsController@index')->name('horizon.failed-jobs.index');
    Route::get('/jobs/failed/{id}', 'FailedJobsController@show')->name('horizon.failed-jobs.show');
    Route::get('/jobs/failed/{id}/parameters', 'RetryController@parameters')->name('horizonxflow.retry-jobs.parameters');
    Route::post('/jobs/retry/{id}', 'RetryController@store')->name('horizon.retry-jobs.show');
    Route::post('/jobs/{id}/cancel', 'JobControlController@cancel')->name('horizonxflow.jobs.cancel');
    Route::get('/jobs/{id}/run', 'RunControlController@show')->name('horizonxflow.jobs.run');

    // Job Dispatch Routes...
    Route::get('/jobs/dispatchable', 'JobDispatchController@index')->name('horizonxflow.jobs.dispatchable');
    Route::get('/jobs/dispatchable/parameters', 'JobDispatchController@parameters')->name('horizonxflow.jobs.dispatchable-parameters');
    Route::post('/jobs/dispatch', 'JobDispatchController@store')->name('horizonxflow.jobs.dispatch');
    Route::get('/jobs/{id}', 'JobsController@show')->name('horizon.jobs.show');
});

// Catch-all Route...
Route::get('/{view?}', 'HomeController@index')->where('view', '(.*)')->name('horizon.index');
