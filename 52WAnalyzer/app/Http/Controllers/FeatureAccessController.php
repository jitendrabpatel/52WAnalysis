<?php

namespace App\Http\Controllers;

use App\Models\FeatureAccessSetting;
use App\Services\FeatureAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class FeatureAccessController extends Controller
{
    public function index(FeatureAccess $features): View
    {
        $grouped = collect($features->catalog())
            ->map(fn (array $feature, string $key): array => $feature + ['key' => $key])
            ->groupBy('group');

        return view('admin.features', [
            'features' => $features,
            'groups' => $grouped,
            'categories' => FeatureAccess::CATEGORIES,
            'lastChange' => FeatureAccessSetting::query()->with('updatedBy:id,name')->latest('updated_at')->first(),
        ]);
    }

    public function update(Request $request, FeatureAccess $features): RedirectResponse
    {
        $validated = $request->validate([
            'live' => ['array'],
            'live.*' => ['in:0,1'],
            'access' => ['array'],
            'access.*' => ['array'],
            'access.*.*' => ['in:0,1'],
        ]);

        foreach (array_keys($features->catalog()) as $key) {
            if (! isset($validated['access'][$key])) {
                continue;
            }

            $categories = [];
            foreach (array_keys(FeatureAccess::CATEGORIES) as $category) {
                $categories[$category] = ($validated['access'][$key][$category] ?? '0') === '1';
            }

            $features->save($key, ($validated['live'][$key] ?? '1') === '1', $categories, $request->user());
        }

        return redirect()->route('admin.features.index')->with('success', 'Feature access saved. Changes apply immediately.');
    }

    public function reset(string $feature, FeatureAccess $features): RedirectResponse
    {
        abort_unless($features->exists($feature), 404);

        $features->reset($feature);

        return redirect()->route('admin.features.index')
            ->with('success', $features->catalog()[$feature]['label'].' was reset to its default access.');
    }
}
