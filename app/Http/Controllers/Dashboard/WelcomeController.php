<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\Matche;
use Carbon\Carbon;
use Illuminate\Http\Request;

class WelcomeController extends Controller
{
    public function index()
    {
        $page_title = __('site.global.dashboard');
        $page_description = 'Some description for the page';

        $todayStart = Carbon::today();
        $tomorrowStart = Carbon::tomorrow();
        $yesterdayStart = Carbon::yesterday();

        $todayMatches = Matche::query()
            ->where('match_date', '>=', $todayStart)
            ->where('match_date', '<', $tomorrowStart)
            ->with(['team1', 'team2', 'competition'])
            ->orderBy('match_date')
            ->paginate(15, ['*'], 'today_page')
            ->appends(request()->query());

        $tomorrowMatches = Matche::query()
            ->where('match_date', '>=', $tomorrowStart)
            ->where('match_date', '<', $tomorrowStart->copy()->addDay())
            ->with(['team1', 'team2', 'competition'])
            ->orderBy('match_date')
            ->paginate(15, ['*'], 'tomorrow_page')
            ->appends(request()->query());

        $yesterdayMatches = Matche::query()
            ->where('match_date', '>=', $yesterdayStart)
            ->where('match_date', '<', $todayStart)
            ->with(['team1', 'team2', 'competition'])
            ->orderBy('match_date')
            ->paginate(15, ['*'], 'yesterday_page')
            ->appends(request()->query());

        return view('dashboard.welcome', compact(
            'page_title',
            'page_description',
            'todayMatches',
            'tomorrowMatches',
            'yesterdayMatches'
        ));
    }
}
