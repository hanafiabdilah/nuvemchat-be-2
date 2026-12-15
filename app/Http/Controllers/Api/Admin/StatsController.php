<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Support\CountedCustomers;
use App\Support\GrowthStats;

class StatsController extends Controller
{
    /**
     * Platform-wide totals + 12-month cumulative growth for the dashboard.
     * Courtesy workspaces are not in any of them; `courtesy` says how many.
     */
    public function index()
    {
        return response()->json([
            'data' => [
                'customers' => CountedCustomers::tenants()->count(),
                'courtesy' => count(CountedCustomers::excludedIds()),
                'users' => CountedCustomers::users()->count(),
                'connections' => CountedCustomers::connections()->count(),
                'conversations' => CountedCustomers::conversations()->count(),
                'contacts' => CountedCustomers::contacts()->count(),
                'growth' => [
                    'customers' => GrowthStats::cumulative(fn () => CountedCustomers::tenants()),
                    'users' => GrowthStats::cumulative(fn () => CountedCustomers::users()),
                    'connections' => GrowthStats::cumulative(fn () => CountedCustomers::connections()),
                    'conversations' => GrowthStats::cumulative(fn () => CountedCustomers::conversations()),
                ],
            ],
        ]);
    }
}
