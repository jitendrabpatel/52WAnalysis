<?php

namespace App\Http\Controllers;

use App\Services\SiteSearch;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SearchController extends Controller
{
    /**
     * Results page for the header search: stocks, sectors, funds and pages, limited to what the user's plan includes.
     */
    public function index(Request $request, SiteSearch $search): View
    {
        $validated = $request->validate(['q' => ['nullable', 'string', 'max:100']]);

        return view('search.index', ['results' => $search->search((string) ($validated['q'] ?? ''), $request->user())]);
    }
}
