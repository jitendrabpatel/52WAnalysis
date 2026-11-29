<?php

namespace App\Http\Controllers;

use App\Http\Concerns\RespondsWithJson;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Display settings (theme, text size, font, weight, contrast, spacing...), saved on the account so
 * they apply on every device the user signs in on.
 */
class DisplaySettingsController extends Controller
{
    use RespondsWithJson;

    public function edit(Request $request): View
    {
        return view('settings.display', [
            'settings' => config('display.settings'),
            'current' => $request->user()->displaySettings(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        if ($request->boolean('reset')) {
            $request->user()->forceFill(['display_preferences' => null])->save();

            return redirect()->route('settings.display')->with('status', 'Display settings are back to their defaults.');
        }

        $rules = [];
        foreach (config('display.settings') as $key => $setting) {
            $rules[$key] = ['required', 'string', Rule::in(array_keys($setting['options']))];
        }

        $request->user()->forceFill(['display_preferences' => $request->validate($rules)])->save();

        return redirect()->route('settings.display')->with('status', 'Display settings saved. They now apply on every device you sign in on.');
    }

    /**
     * The light/dark button in the header saves straight to the account.
     */
    public function theme(Request $request): JsonResponse
    {
        $validated = $request->validate(['theme' => ['required', Rule::in(array_keys(config('display.settings.theme.options')))]]);
        $user = $request->user();
        $user->forceFill(['display_preferences' => ['theme' => $validated['theme']] + $user->displaySettings()])->save();

        return $this->jsonSuccess(['theme' => $validated['theme']]);
    }
}
