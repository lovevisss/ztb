<?php

namespace App\Http\Controllers;

use App\Services\ProcurementAccess;
use App\Services\ProcurementStatistics;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function pending(Request $request, ProcurementAccess $access): Response
    {
        return Inertia::render('procurement/PendingWork', [
            'projects' => $access->executableQuery($request->user())
                ->whereIn('status', ['approved', 'executing', 'execution_completed'])
                ->orderBy('updated_at')->orderBy('id')
                ->paginate(15, ['id', 'title', 'project_number', 'application_form', 'status'])->withQueryString(),
        ]);
    }

    public function __invoke(Request $request, ProcurementStatistics $statistics, ProcurementAccess $access): Response
    {
        $records = $statistics->records($request->user(), []);
        $data = $statistics->dashboard($records);
        $pending = $access->executableQuery($request->user())->whereIn('status', ['approved', 'executing', 'execution_completed']);

        return Inertia::render('Dashboard', [
            'summary' => $data['summary'],
            'pendingWorkCount' => (clone $pending)->count(),
            'pendingProjects' => $pending->orderBy('updated_at')->orderBy('id')->limit(5)->get(['id', 'title', 'status']),
            'monthlyTrend' => $data['monthlyTrend'],
            'purchaseTypes' => $data['byPurchaseType'],
            'recentProjects' => $records->take(6)->values(),
        ]);
    }
}
