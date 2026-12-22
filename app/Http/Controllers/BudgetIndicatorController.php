<?php

namespace App\Http\Controllers;

use App\Console\Commands\SyncBudgetIndicators;
use App\Services\BudgetIndicators;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class BudgetIndicatorController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $selected = $request->validate([
            'selected' => ['sometimes', 'array', 'max:100'],
            'selected.*' => ['integer', 'min:1'],
        ]);

        return response()->json([
            ...$this->listing($request),
            'selected' => BudgetIndicators::selected($selected['selected'] ?? []),
        ]);
    }

    public function manage(Request $request): Response
    {
        abort_unless($request->user()->hasAnyRole(['system_admin']), 403);

        return Inertia::render('admin/BudgetIndicators', [
            'summary' => BudgetIndicators::summary(),
            'listing' => $this->listing($request, true),
            'filters' => $request->only('q', 'department', 'status'),
        ]);
    }

    public function sync(Request $request): RedirectResponse
    {
        abort_unless($request->user()->hasAnyRole(['system_admin']), 403);
        $exitCode = Artisan::call('procurement:sync-budgets');
        if ($exitCode !== 0) {
            return back()->withErrors(['budget_sync' => $exitCode === SyncBudgetIndicators::BUSY
                ? '经费同步正在进行，请稍后刷新页面查看。'
                : '经费同步失败，请检查学校数据源及应用日志后重试。']);
        }

        return back()->with('status', trim(Artisan::output()));
    }

    private function listing(Request $request, bool $admin = false): array
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'department' => ['nullable', 'string', 'max:64'],
            'status' => ['nullable', 'string', 'max:32'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $query = DB::table('budget_indicators')
            ->where('source', 'school_source')
            ->select([
                'id', 'code', 'name', 'director', 'department_code',
                'department_name', 'status', 'available_cents', 'charge_sno',
            ]);
        if (filled($filters['q'] ?? null)) {
            $term = trim($filters['q']);
            $query->where(function ($nested) use ($term) {
                $nested->where('name', 'like', '%'.$term.'%')
                    ->orWhere('code', 'like', '%'.$term.'%')
                    ->orWhere('director', 'like', '%'.$term.'%');
            });
        }
        if (filled($filters['department'] ?? null)) {
            $query->where('department_code', $filters['department']);
        }
        if (filled($filters['status'] ?? null)) {
            $filters['status'] === '__null'
                ? $query->whereNull('status')
                : $query->where('status', $filters['status']);
        }
        $page = $query->orderBy('name')->orderBy('id')->paginate(25);
        if ($admin) {
            $accounts = DB::table('users')->where('is_active', true)
                ->whereIn('school_account', $page->getCollection()->pluck('charge_sno')->filter()->unique())
                ->pluck('school_account')->flip();
            $page->through(function ($row) use ($accounts) {
                $row->resolved = $accounts->has($row->charge_sno);

                return $row;
            });
        } else {
            $page->through(BudgetIndicators::forDisplay(...));
        }
        $departments = DB::table('budget_indicators')
            ->where('source', 'school_source')
            ->whereNotNull('department_code')->where('department_code', '!=', '')
            ->selectRaw('department_code as code, MAX(department_name) as name')
            ->groupBy('department_code')->orderBy('department_code')->get();
        $statuses = DB::table('budget_indicators')->where('source', 'school_source')
            ->distinct()->orderBy('status')->pluck('status');

        return [
            'data' => $page->items(), 'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(), 'total' => $page->total(),
            'source_total' => DB::table('budget_indicators')->where('source', 'school_source')->count(),
            'departments' => $departments, 'statuses' => $statuses,
        ];
    }
}
