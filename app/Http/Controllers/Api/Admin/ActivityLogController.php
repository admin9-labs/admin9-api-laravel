<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Filters\ActivityLogFilter;
use App\Http\Requests\Admin\ListActivityLogsRequest;
use App\Http\Resources\Admin\ActivityLogResourceCollection;
use Spatie\Activitylog\Models\Activity;

class ActivityLogController extends Controller
{
    public function index(ListActivityLogsRequest $request): ActivityLogResourceCollection
    {
        return new ActivityLogResourceCollection(
            Activity::query()
                ->filter(ActivityLogFilter::class, $request->validated())
                ->orderByDesc('id')
                ->paginate(...$request->pagination())
        );
    }
}
