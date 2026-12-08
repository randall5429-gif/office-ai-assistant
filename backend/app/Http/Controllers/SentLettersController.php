<?php

namespace App\Http\Controllers;

use App\Models\SentLetter;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Dashboard → Sent: the letters sent to each company, by date, and marking them done. */
class SentLettersController extends Controller
{
    public function index(Request $request): View
    {
        $show = $request->query('show') === 'all' ? 'all' : 'open';
        $search = trim((string) $request->query('q', ''));
        $letters = SentLetter::query()
            ->when($show === 'open', fn ($q) => $q->whereNull('done_on'))
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('company_name', 'like', "%{$search}%")->orWhere('matter', 'like', "%{$search}%")))
            ->orderBy('company_name')->orderBy('sent_on')->orderBy('id')
            ->paginate(100)->withQueryString();

        return view('dashboard.sent', [
            'letters' => $letters,
            'show' => $show,
            'search' => $search,
            'open' => SentLetter::open()->count(),
            'total' => SentLetter::count(),
            'today' => SentLetter::today(),
        ]);
    }

    public function done(Request $request, SentLetter $letter): RedirectResponse
    {
        $data = $request->validate(['done_on' => ['nullable', 'date', 'before_or_equal:tomorrow']]);
        $on = filled($data['done_on'] ?? null) ? CarbonImmutable::parse($data['done_on'])->startOfDay() : null;
        $letter->settle('dashboard', $on);

        return back()->with('status', "Marked done: {$letter->company_name}, {$letter->matter}.");
    }

    public function reopen(SentLetter $letter): RedirectResponse
    {
        $letter->reopen();

        return back()->with('status', "Not done again: {$letter->company_name}, {$letter->matter}.");
    }
}
