<?php

use App\Models\GenerationProfile;
use App\Models\GenerationRun;
use App\Services\Generation\GenerationRunService;
use App\Services\Generation\GenerationSourceSelector;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component
{
    use WithPagination;

    public ?string $errorMessage = null;
    public string $search = '';
    public string $categoryFilter = '';
    public string $countryFilter = '';
    public string $languageFilter = '';
    public string $sortBy = 'name';
    public string $sortDirection = 'asc';

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'categoryFilter', 'countryFilter', 'languageFilter', 'sortBy', 'sortDirection'], true)) {
            $this->resetPage('profilesPage');
        }
    }

    public function resetFilters(): void
    {
        $this->reset('search', 'categoryFilter', 'countryFilter', 'languageFilter', 'sortBy', 'sortDirection');
        $this->resetPage('profilesPage');
    }

    public function startGeneration(
        int $profileId,
        GenerationRunService $service
    ): void {
        $this->errorMessage = null;

        $profile = GenerationProfile::query()
            ->findOrFail($profileId);

        if ($profile->status !== 'active') {
            $this->errorMessage =
                'Activate the generation profile before starting.';

            return;
        }

        try {
            $run = $service->create($profile);
            $queued = $service->dispatch($run);

            session()->flash(
                'success',
                "Generation Run #{$run->id} created. {$queued} Discovery Runs queued."
            );

            $this->resetPage('runsPage');
        } catch (\Throwable $e) {
            report($e);

            $this->errorMessage =
                'Could not start generation. Check application logs.';
        }
    }

    public function stopGeneration(int $id): void
    {
        app(\App\Services\Generation\GenerationStopService::class)->stop($id);
    }

    public function formatFreshness(int $minutes): string
    {
        if ($minutes >= 1440 && $minutes % 1440 === 0) {
            $days = intdiv($minutes, 1440);

            return $days . ($days === 1 ? ' day' : ' days');
        }

        if ($minutes >= 60 && $minutes % 60 === 0) {
            $hours = intdiv($minutes, 60);

            return $hours . ($hours === 1 ? ' hour' : ' hours');
        }

        return $minutes . ' min';
    }

    public function with(): array
    {
        $allProfiles = GenerationProfile::query()
            ->with('sources')
            ->orderBy('name')
            ->orderBy('id')
            ->get();

        $selector = app(GenerationSourceSelector::class);
        $sourceSettings = [];
        $sourceCache = [];
        $categoryOptions = [];
        $countryOptions = [];
        $languageOptions = [];

        foreach ($allProfiles as $profile) {
            $key = $profile->sources->pluck('id')->sort()->implode(',');
            $sources = $sourceCache[$key] ??= $selector->select($profile);

            $categories = $sources->flatMap(fn ($source) => $source->categories)
                ->pluck('name', 'id')->all();
            $countries = $sources->flatMap(fn ($source) => $source->countries->concat(
                $source->countryGroups->flatMap(fn ($group) => $group->countries)
            ))->unique('id');
            $countryNames = $countries->pluck('name', 'id')->all();
            $languages = $sources->pluck('language')->filter()->pluck('name', 'id')->all();

            $categoryOptions += $categories;
            $countryOptions += $countryNames;
            $languageOptions += $languages;

            $sourceSettings[$profile->id] = [
                'categories' => collect($categories)->unique()->sort(SORT_NATURAL | SORT_FLAG_CASE)->implode(', '),
                'geo' => $countries->pluck('iso2')->unique()->sort()->implode(', '),
                'languages' => collect($languages)->unique()->sort(SORT_NATURAL | SORT_FLAG_CASE)->implode(', '),
                'category_ids' => array_map('strval', array_keys($categories)),
                'country_ids' => array_map('strval', array_keys($countryNames)),
                'language_ids' => array_map('strval', array_keys($languages)),
                'country_names' => implode(', ', $countryNames),
                'source_names' => $sources->pluck('name')->implode(', '),
                'source_domains' => $sources->pluck('domain')->implode(', '),
                'count' => $sources->count(),
            ];
        }

        asort($categoryOptions, SORT_NATURAL | SORT_FLAG_CASE);
        asort($countryOptions, SORT_NATURAL | SORT_FLAG_CASE);
        asort($languageOptions, SORT_NATURAL | SORT_FLAG_CASE);

        $search = mb_strtolower(trim($this->search));
        $filtered = $allProfiles->filter(function ($profile) use ($sourceSettings, $search) {
            $settings = $sourceSettings[$profile->id];
            if ($this->categoryFilter !== '' && !in_array($this->categoryFilter, $settings['category_ids'], true)) {
                return false;
            }
            if ($this->countryFilter !== '' && !in_array($this->countryFilter, $settings['country_ids'], true)) {
                return false;
            }
            if ($this->languageFilter !== '' && !in_array($this->languageFilter, $settings['language_ids'], true)) {
                return false;
            }
            $haystack = implode(' ', [
                $profile->id, $profile->name, $settings['categories'], $settings['geo'],
                $settings['country_names'], $settings['languages'], $settings['source_names'],
                $settings['source_domains'], $profile->sources->pluck('name')->implode(', '),
            ]);
            return $search === '' || str_contains(mb_strtolower($haystack), $search);
        });

        $sortBy = in_array($this->sortBy, ['name', 'categories', 'geo', 'languages'], true)
            ? $this->sortBy : 'name';
        $descending = $this->sortDirection === 'desc';
        $filtered = $filtered->sortBy(
            fn ($profile) => $sortBy === 'name' ? $profile->name : $sourceSettings[$profile->id][$sortBy],
            SORT_NATURAL | SORT_FLAG_CASE,
            $descending
        )->values();

        $perPage = 15;
        $page = min(max(1, $this->getPage('profilesPage')), max(1, (int) ceil($filtered->count() / $perPage)));
        $profiles = new LengthAwarePaginator(
            $filtered->forPage($page, $perPage)->values(),
            $filtered->count(), $perPage, $page,
            ['path' => request()->url(), 'pageName' => 'profilesPage']
        );

        return [
            'profiles' => $profiles,
            'sourceSettings' => $sourceSettings,
            'categoryOptions' => $categoryOptions,
            'countryOptions' => $countryOptions,
            'languageOptions' => $languageOptions,

            'generationRuns' => GenerationRun::query()
                ->with(['generationProfile', 'discoveryRuns.extractionBatches', 'linkedMarketGenerationRuns'])
                ->withCount([
                    'discoveryRuns',
                    'markets as new_markets_count',

                    'discoveryRuns as completed_discovery_runs_count'
                    => fn ($query) =>
                    $query->where('status', 'completed'),

                    'discoveryRuns as failed_discovery_runs_count'
                    => fn ($query) =>
                    $query->where('status', 'failed'),
                ])
                ->orderByDesc('id')
                ->paginate(15, ['*'], 'runsPage'),
        ];
    }
};
?>

<div class="space-y-6" wire:poll.10s>

    {{-- Page header --}}
    <div class="flex flex-wrap items-center justify-between gap-4">

        <div>
            <h1 class="text-3xl font-bold text-gray-900">
                Generation
            </h1>

            <p class="mt-2 text-gray-500">
                Launch generation and monitor its progress.
            </p>
        </div>

        <a
            href="{{ route('admin.generation-profiles.create') }}"
            wire:navigate
            class="inline-flex items-center gap-2 rounded-lg
                   bg-blue-600 px-5 py-3 text-sm font-semibold
                   text-white shadow-sm transition hover:bg-blue-700"
        >
            <svg
                xmlns="http://www.w3.org/2000/svg"
                class="h-5 w-5"
                fill="none"
                viewBox="0 0 24 24"
                stroke="currentColor"
                stroke-width="2"
            >
                <path
                    stroke-linecap="round"
                    stroke-linejoin="round"
                    d="M12 4v16m8-8H4"
                />
            </svg>

            Create Generation Profile
        </a>

    </div>

    {{-- Success message --}}
    @if (session('success'))
        <div class="rounded-lg border border-green-200
                    bg-green-50 p-4 text-sm text-green-800">
            {{ session('success') }}
        </div>
    @endif

    {{-- Error message --}}
    @if ($errorMessage)
        <div class="rounded-lg border border-red-200
                    bg-red-50 p-4 text-sm text-red-800">
            {{ $errorMessage }}
        </div>
    @endif

    {{-- Generation Profiles --}}
    <section class="overflow-hidden rounded-xl
                    bg-white shadow-sm">

        <div class="flex flex-wrap items-center justify-between
                    gap-3 border-b border-gray-200 px-6 py-5">

            <div>
                <h2 class="text-xl font-semibold text-gray-900">
                    Generation Profiles
                </h2>

                <p class="mt-1 text-sm text-gray-500">
                    Configure sources and launch new generation runs.
                </p>
            </div>

            <span class="rounded-full bg-gray-100
                         px-3 py-1 text-sm text-gray-600">
                {{ $profiles->total() }} profiles
            </span>

        </div>

        <div class="border-b border-gray-200 px-6 py-4 space-y-3">
            <input type="search" wire:model.live.debounce.350ms="search"
                   placeholder="Search profiles by name, ID, source, category, country or language..."
                   class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm" />
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-6">
                <label class="text-xs font-medium text-gray-600">Categories
                    <select wire:model.live="categoryFilter" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                        <option value="">All categories</option>
                        @foreach ($categoryOptions as $id => $name)
                            <option value="{{ $id }}">{{ $name }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="text-xs font-medium text-gray-600">Countries
                    <select wire:model.live="countryFilter" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                        <option value="">All countries</option>
                        @foreach ($countryOptions as $id => $name)
                            <option value="{{ $id }}">{{ $name }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="text-xs font-medium text-gray-600">Languages
                    <select wire:model.live="languageFilter" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                        <option value="">All languages</option>
                        @foreach ($languageOptions as $id => $name)
                            <option value="{{ $id }}">{{ $name }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="text-xs font-medium text-gray-600">Sort by
                    <select wire:model.live="sortBy" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                        <option value="name">Profile name</option>
                        <option value="categories">Category</option>
                        <option value="geo">Country (ISO code)</option>
                        <option value="languages">Language</option>
                    </select>
                </label>
                <label class="text-xs font-medium text-gray-600">Direction
                    <select wire:model.live="sortDirection" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                        <option value="asc">A-Z</option>
                        <option value="desc">Z-A</option>
                    </select>
                </label>
                <button type="button" wire:click="resetFilters" class="self-end rounded-lg border border-gray-300 px-3 py-2 text-sm hover:bg-gray-100">Reset filters</button>
            </div>
        </div>

        <div class="overflow-x-auto">

            <table class="w-full text-left text-sm">

                <thead class="border-b border-gray-200
                              bg-gray-50 text-gray-600">

                <tr>
                    <th class="px-5 py-4">Profile</th>
                    <th class="px-5 py-4">Categories</th>
                    <th class="px-5 py-4">GEO</th>
                    <th class="px-5 py-4">Languages</th>
                    <th class="px-5 py-4">Sources</th>
                    <th class="px-5 py-4">Freshness</th>
                    <th class="px-5 py-4">Status</th>
                    <th class="px-5 py-4">Actions</th>
                </tr>

                </thead>

                <tbody class="divide-y divide-gray-100">

                @forelse ($profiles as $profile)

                    <tr
                        wire:key="profile-{{ $profile->id }}"
                        class="transition hover:bg-gray-50"
                    >

                        {{-- Profile --}}
                        <td class="px-5 py-4">

                            <div class="font-medium text-gray-900">
                                {{ $profile->name }}
                            </div>

                            <div class="mt-1 text-xs text-gray-400">
                                ID: {{ $profile->id }}
                            </div>

                        </td>

                        {{-- Categories --}}
                        <td class="px-5 py-4 text-gray-700">
                            {{ $sourceSettings[$profile->id]['categories'] ?: 'вЂ”' }}
                        </td>

                        {{-- GEO --}}
                        <td class="px-5 py-4 text-gray-700">
                            {{ $sourceSettings[$profile->id]['geo'] ?: 'вЂ”' }}
                        </td>

                        {{-- Languages --}}
                        <td class="px-5 py-4 text-gray-700">
                            {{ $sourceSettings[$profile->id]['languages'] ?: 'вЂ”' }}
                        </td>

                        {{-- Sources --}}
                        <td class="px-5 py-4 text-gray-700">

                            @if ($profile->sources->isEmpty())
                                <span class="text-gray-500">
                                    All active sources
                                </span>
                            @else
                                {{ $profile->sources->pluck('name')->join(', ') }}
                            @endif

                            <div class="mt-1 text-xs text-gray-500">
                                {{ $sourceSettings[$profile->id]['count'] }} eligible source(s)
                            </div>

                        </td>

                        {{-- Freshness --}}
                        <td class="whitespace-nowrap px-5 py-4">

                            <span class="rounded-md bg-indigo-50
                                         px-2.5 py-1 text-xs
                                         font-medium text-indigo-700">

                                {{ $this->formatFreshness((int) $profile->freshness_minutes) }}

                            </span>

                        </td>

                        {{-- Profile status --}}
                        <td class="whitespace-nowrap px-5 py-4">

                            @php
                                $profileStatusClass = match ($profile->status) {
                                    'active' => 'bg-green-100 text-green-800',
                                    'disabled' => 'bg-gray-100 text-gray-600',
                                    'draft' => 'bg-yellow-100 text-yellow-800',
                                    default => 'bg-gray-100 text-gray-700',
                                };
                            @endphp

                            <span class="rounded-full px-3 py-1
                                         text-xs font-medium
                                         {{ $profileStatusClass }}">

                                {{ ucfirst($profile->status) }}

                            </span>

                        </td>

                        {{-- Actions --}}
                        <td class="px-5 py-4">

                            <div class="flex items-center gap-2">

                                {{-- Edit profile --}}
                                <a
                                    href="{{ route('admin.generation-profiles.edit', ['profile' => $profile->id]) }}"
                                    wire:navigate
                                    class="whitespace-nowrap rounded-lg
                                           border border-gray-300 bg-white
                                           px-3 py-2 text-sm font-medium
                                           text-gray-700 transition
                                           hover:bg-gray-100"
                                >
                                    Edit
                                </a>

                                {{-- Start generation --}}
                                <button
                                    type="button"
                                    wire:click="startGeneration({{ $profile->id }})"
                                    wire:confirm="Start generation for profile {{ $profile->name }}? Discovery and Gemini requests may incur charges."
                                    wire:loading.attr="disabled"
                                    wire:target="startGeneration({{ $profile->id }})"
                                    @disabled($profile->status !== 'active')
                                    class="whitespace-nowrap rounded-lg
                                           bg-blue-600 px-4 py-2
                                           text-sm font-medium text-white
                                           transition hover:bg-blue-700
                                           disabled:cursor-not-allowed
                                           disabled:opacity-40"
                                >

                                    <span
                                        wire:loading.remove
                                        wire:target="startGeneration({{ $profile->id }})"
                                    >
                                        Start
                                    </span>

                                    <span
                                        wire:loading
                                        wire:target="startGeneration({{ $profile->id }})"
                                    >
                                        Starting...
                                    </span>

                                </button>

                            </div>

                        </td>

                    </tr>

                @empty

                    <tr>

                        <td colspan="8"
                            class="px-5 py-12 text-center">

                            <p class="font-medium text-gray-700">
                                No generation profiles match the current filters.
                            </p>

                            <a
                                href="{{ route('admin.generation-profiles.create') }}"
                                wire:navigate
                                class="mt-3 inline-block text-sm
                                       font-medium text-blue-600
                                       hover:text-blue-800"
                            >
                                Create your first generation profile
                            </a>

                        </td>

                    </tr>

                @endforelse

                </tbody>

            </table>

        </div>

        @if ($profiles->hasPages())
            <div class="border-t border-gray-200 px-5 py-4">
                {{ $profiles->links() }}
            </div>
        @endif

    </section>

    {{-- Generation Runs --}}
    <section class="overflow-hidden rounded-xl
                    bg-white shadow-sm">

        <div class="flex flex-wrap items-center justify-between
                    gap-3 border-b border-gray-200 px-6 py-5">

            <div>

                <h2 class="text-xl font-semibold text-gray-900">
                    Generation Runs
                </h2>

                <p class="mt-1 text-sm text-gray-500">
                    Statuses refresh automatically every 10 seconds.
                </p>

            </div>

            <span class="rounded-full bg-gray-100
                         px-3 py-1 text-sm text-gray-600">
                {{ $generationRuns->total() }} runs
            </span>

        </div>

        <div class="overflow-x-auto">

            <table class="w-full text-left text-sm">

                <thead class="border-b border-gray-200
                              bg-gray-50 text-gray-600">

                <tr>
                    <th class="px-5 py-4">Run</th>
                    <th class="px-5 py-4">Profile</th>
                    <th class="px-5 py-4">Discovery</th>
                    <th class="px-5 py-4">Completed</th>
                    <th class="px-5 py-4">Failed</th>
                    <th class="px-5 py-4">Status</th>
                    <th class="px-5 py-4">Created</th>
                </tr>

                </thead>

                <tbody class="divide-y divide-gray-100">

                @forelse ($generationRuns as $run)

                    <tr
                        wire:key="generation-run-{{ $run->id }}"
                        class="transition hover:bg-gray-50"
                    >

                        {{-- Run ID --}}
                        <td class="whitespace-nowrap px-5 py-4
                                   font-semibold text-gray-900">
                            #{{ $run->id }}
                        </td>

                        {{-- Profile --}}
                        <td class="px-5 py-4 text-gray-700">
                            {{ $run->generationProfile?->name ?? 'вЂ”' }}
                        </td>

                        {{-- Total Discovery Runs --}}
                        <td class="px-5 py-4 font-medium">
                            {{ $run->discovery_runs_count }}
                        </td>

                        {{-- Completed Discovery Runs --}}
                        <td class="px-5 py-4">

                            <span class="font-medium text-green-700">
                                {{ $run->completed_discovery_runs_count }}
                            </span>

                        </td>

                        {{-- Failed Discovery Runs --}}
                        <td class="px-5 py-4">

                            <span class="font-medium
                                {{ $run->failed_discovery_runs_count > 0
                                    ? 'text-red-600'
                                    : 'text-gray-400' }}">

                                {{ $run->failed_discovery_runs_count }}

                            </span>

                        </td>

                        {{-- Generation status --}}
                        <td class="whitespace-nowrap px-5 py-4">

                            @php
                                $statusClass = match ($run->status) {
                                    'completed' => 'bg-green-100 text-green-800',
                                    'failed' => 'bg-red-100 text-red-800',
                                    'running' => 'bg-blue-100 text-blue-800',
                                    'stopping', 'partially_completed' => 'bg-yellow-100 text-yellow-800',
                                    'stopped' => 'bg-gray-100 text-gray-700',
                                    'pending' => 'bg-yellow-100 text-yellow-800',
                                    default => 'bg-gray-100 text-gray-700',
                                };
                            @endphp

                            <span class="rounded-full px-3 py-1
                                         text-xs font-medium
                                         {{ $statusClass }}">

                                {{ ucfirst($run->status) }}
                            @if(in_array($run->status, ['pending','running'], true))
                                <button type="button" wire:click="stopGeneration({{ $run->id }})" wire:confirm="Stop this generation?" class="ml-2 text-red-600">Stop</button>
                            @endif
                            <div class="text-xs text-gray-500 mt-1">Tokens: {{ number_format($run->total_tokens) }}</div>
                            @php($batches = $run->discoveryRuns->flatMap->extractionBatches)
                            <div class="text-xs text-gray-500 mt-1">Extraction: {{ $batches->where('status', 'completed')->count() }} / {{ $batches->count() }}</div>
                            <div class="text-xs text-gray-500">Deduplication: {{ $batches->sum('deduplication_next_index') }} / {{ $batches->sum('events_count') }}</div>
                            <div class="text-xs text-gray-500">New: {{ $batches->sum('deduplication_new_count') }} · Duplicates: {{ $batches->sum('deduplication_duplicate_count') }} · Errors: {{ $batches->sum('deduplication_failed_count') }}</div>
                            <div class="text-xs text-gray-500">New markets: {{ $run->new_markets_count }}</div>

                            </span>

                        </td>

                        {{-- Created --}}
                        <td class="whitespace-nowrap px-5 py-4
                                   text-gray-500">

                            {{ $run->created_at?->format('d.m.Y H:i') ?? 'вЂ”' }}

                        </td>

                    </tr>

                @empty

                    <tr>

                        <td colspan="7"
                            class="px-5 py-12 text-center
                                   text-gray-500">

                            No generation runs yet.

                        </td>

                    </tr>

                @endforelse

                </tbody>

            </table>

        </div>

        @if ($generationRuns->hasPages())

            <div class="border-t border-gray-200 px-5 py-4">
                {{ $generationRuns->links() }}
            </div>

        @endif

    </section>

</div>
