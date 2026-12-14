<?php

use App\Models\DiscoveryRun;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithPagination;

new #[Layout('layouts.app')] class extends Component
{
    use WithPagination;

    public string $status = 'all';

    public string $search = '';

    public ?int $selectedRunId = null;

    public function updatedStatus(): void
    {
        $this->resetPage();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function selectRun(int $id): void
    {
        $this->selectedRunId = $id;
    }

    public function closeDetails(): void
    {
        $this->selectedRunId = null;
    }

    public function with(): array
    {
        $query = DiscoveryRun::query()
            ->with([
                'source',

                'generationProfile',
            ]);

        if ($this->status !== 'all') {
            $query->where('status', $this->status);
        }

        if (trim($this->search) !== '') {
            $search = trim($this->search);

            $query->where(function (Builder $q) use ($search) {
                $q->whereHas('source', function (Builder $source) use ($search) {
                    $source->where(
                        'name',
                        'like',
                        '%' . $search . '%'
                    );
                });

                if (ctype_digit($search)) {
                    $q->orWhere('id', (int) $search)
                        ->orWhere('generation_run_id', (int) $search);
                }
            });
        }

        $selectedRun = null;

        if ($this->selectedRunId !== null) {
            $selectedRun = DiscoveryRun::query()
                ->with([
                    'source',

                    'generationProfile',
                    'sourceArticles',
                ])
                ->find($this->selectedRunId);
        }

        return [
            'runs' => $query
                ->latest('id')
                ->paginate(15),

            'selectedRun' => $selectedRun,

            'stats' => [
                'total' => DiscoveryRun::count(),

                'completed' => DiscoveryRun::where(
                    'status',
                    'completed'
                )->count(),

                'failed' => DiscoveryRun::where(
                    'status',
                    'failed'
                )->count(),

                'articles' => DiscoveryRun::sum(
                    'accepted_count'
                ),
                'running' => DiscoveryRun::where('status', 'running')->count(),
                'pending' => DiscoveryRun::where('status', 'pending')->count(),
            ],
        ];
    }
};
?>

<div wire:poll.5s class="space-y-6">

    {{-- Success notification --}}
    @if (session('success'))
        <div class="rounded-lg border border-green-200 bg-green-50 p-4 text-sm text-green-800">
            {{ session('success') }}
        </div>
    @endif

    {{-- Page heading --}}
    <div class="flex flex-wrap items-center justify-between gap-4">

        <div>
            <h1 class="text-2xl font-bold text-slate-900">
                Discovery
            </h1>

            <p class="mt-1 text-sm text-slate-500">
                Automatic article discovery and execution history
            </p>
        </div>

    </div>

    {{-- Statistics --}}
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3">

        @foreach ([
            ['label' => 'Total Runs', 'value' => $stats['total']],
            ['label' => 'Completed', 'value' => $stats['completed']],
            ['label' => 'Failed', 'value' => $stats['failed']],
            ['label' => 'Accepted Articles', 'value' => $stats['articles']],
            ['label' => 'Running', 'value' => $stats['running']],
            ['label' => 'Pending', 'value' => $stats['pending']],
        ] as $stat)

            <div
                class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"
            >
                <div class="text-sm font-medium text-slate-500">
                    {{ $stat['label'] }}
                </div>

                <div class="mt-2 text-2xl font-bold text-slate-900">
                    {{ number_format($stat['value'] ?? 0) }}
                </div>
            </div>

        @endforeach

    </div>

    {{-- Discovery runs --}}
    <div class="rounded-xl border border-slate-200 bg-white shadow-sm">

        <div class="flex flex-wrap items-center justify-between gap-4 border-b border-slate-200 p-5">

            <div>
                <h2 class="text-lg font-semibold text-slate-900">
                    Discovery Runs
                </h2>

                <p class="text-sm text-slate-500">
                    History of article discovery executions
                </p>
            </div>

            <div class="flex flex-wrap gap-3">

                <input
                    type="text"
                    wire:model.live.debounce.400ms="search"
                    placeholder="Search source, run or generation ID"
                    class="rounded-lg border border-slate-300 px-3 py-2 text-sm"
                >

                <select
                    wire:model.live="status"
                    class="rounded-lg border border-slate-300 px-3 py-2 text-sm"
                >
                    <option value="all">All statuses</option>
                    <option value="pending">Pending</option>
                    <option value="running">Running</option>
                    <option value="completed">Completed</option>
                    <option value="failed">Failed</option>
                </select>

            </div>

        </div>

        <div class="overflow-x-auto">

            <table class="min-w-full divide-y divide-slate-200 text-sm">

                <thead class="bg-slate-50">
                <tr class="text-left text-xs uppercase tracking-wide text-slate-500">
                    <th class="px-4 py-3">Run</th>
                    <th class="px-4 py-3">Source</th>
                    <th class="px-4 py-3">Generation</th>
                    <th class="px-4 py-3">Status</th>
                    <th class="px-4 py-3">Found</th>
                    <th class="px-4 py-3">Accepted</th>
                    <th class="px-4 py-3">Rejected</th>
                    <th class="px-4 py-3">Finished</th>
                    <th class="px-4 py-3">Started</th>
                    <th class="px-4 py-3"></th>
                </tr>
                </thead>

                <tbody class="divide-y divide-slate-100 bg-white">

                @forelse ($runs as $run)

                    <tr
                        wire:key="discovery-run-{{ $run->id }}"
                        class="hover:bg-slate-50"
                    >

                        <td class="px-4 py-3 font-semibold">
                            #{{ $run->id }}
                        </td>

                        <td class="px-4 py-3">
                            {{ $run->source?->name ?? 'РІР‚вЂќ' }}
                        </td>

                        <td class="px-4 py-3">
                            {{ $run->generation_run_id ? '#' . $run->generation_run_id : 'РІР‚вЂќ' }}
                        </td>

                        <td class="px-4 py-3">

                            @php
                                $statusClass = match ($run->status) {
                                    'completed' => 'bg-green-100 text-green-800',
                                    'failed' => 'bg-red-100 text-red-800',
                                    'running' => 'bg-blue-100 text-blue-800',
                                    'pending' => 'bg-yellow-100 text-yellow-800',
                                    default => 'bg-slate-100 text-slate-700',
                                };
                            @endphp

                            <span
                                class="rounded-full px-2.5 py-1 text-xs font-semibold {{ $statusClass }}"
                            >
                                    {{ ucfirst($run->status) }}
                                </span>

                        </td>

                        <td class="px-4 py-3">
                            {{ $run->found_count ?? 0 }}
                        </td>

                        <td class="px-4 py-3">
                            {{ $run->accepted_count ?? 0 }}
                        </td>

                        <td class="px-4 py-3">
                            {{ $run->rejected_count ?? 0 }}
                        </td>

                        <td class="px-4 py-3">
                            {{ $run->finished_at?->format('Y-m-d H:i') ?? 'РІР‚вЂќ' }}
                        </td>

                        <td class="whitespace-nowrap px-4 py-3 text-slate-500">
                            {{ $run->started_at?->format('Y-m-d H:i') ?? 'РІР‚вЂќ' }}
                        </td>

                        <td class="px-4 py-3">
                            <button
                                type="button"
                                wire:click="selectRun({{ $run->id }})"
                                class="font-medium text-indigo-600 hover:text-indigo-800"
                            >
                                Details
                            </button>
                        </td>

                    </tr>

                @empty

                    <tr>
                        <td
                            colspan="10"
                            class="px-4 py-12 text-center text-slate-500"
                        >
                            No Discovery Runs found.
                        </td>
                    </tr>

                @endforelse

                </tbody>

            </table>

        </div>

        <div class="border-t border-slate-200 p-4">
            {{ $runs->links() }}
        </div>

    </div>

    {{-- Selected run details --}}
    @if ($selectedRun)

        <div
            wire:key="selected-discovery-run-{{ $selectedRun->id }}"
            class="rounded-xl border border-slate-200 bg-white shadow-sm"
        >

            <div class="flex items-center justify-between border-b border-slate-200 p-5">

                <div>
                    <h2 class="text-lg font-semibold text-slate-900">
                        Discovery Run #{{ $selectedRun->id }}
                    </h2>

                    <p class="text-sm text-slate-500">
                        {{ $selectedRun->source?->name ?? 'Unknown source' }}
                    </p>
                </div>

                <button
                    type="button"
                    wire:click="closeDetails"
                    class="rounded-lg border border-slate-300 px-3 py-2 text-sm hover:bg-slate-50"
                >
                    Close
                </button>

            </div>

            <div class="grid grid-cols-2 gap-4 p-5 text-sm md:grid-cols-4">

                <div>
                    <div class="text-slate-500">Status</div>
                    <div class="font-semibold">
                        {{ ucfirst($selectedRun->status) }}
                    </div>
                </div>

                <div>
                    <div class="text-slate-500">Generation</div>
                    <div class="font-semibold">
                        {{ $selectedRun->generation_run_id ? '#' . $selectedRun->generation_run_id : 'РІР‚вЂќ' }}
                    </div>
                </div>

                <div>
                    <div class="text-slate-500">Window From</div>
                    <div class="font-semibold">
                        {{ $selectedRun->window_from?->format('Y-m-d H:i') ?? 'РІР‚вЂќ' }}
                    </div>
                </div>

                <div>
                    <div class="text-slate-500">Window To</div>
                    <div class="font-semibold">
                        {{ $selectedRun->window_to?->format('Y-m-d H:i') ?? 'РІР‚вЂќ' }}
                    </div>
                </div>

                <div>
                    <div class="text-slate-500">Found</div>
                    <div class="font-semibold">
                        {{ $selectedRun->found_count ?? 0 }}
                    </div>
                </div>

                <div>
                    <div class="text-slate-500">Accepted</div>
                    <div class="font-semibold">
                        {{ $selectedRun->accepted_count ?? 0 }}
                    </div>
                </div>

                <div>
                    <div class="text-slate-500">Rejected</div>
                    <div class="font-semibold">
                        {{ $selectedRun->rejected_count ?? 0 }}
                    </div>
                </div>

                <div>
                    <div class="text-slate-500">Finished</div>
                    <div class="font-semibold">
                        {{ $selectedRun->finished_at?->format('Y-m-d H:i') ?? 'РІР‚вЂќ' }}
                    </div>
                </div>

            </div>

            <section class="border-t border-slate-200 p-5 text-sm">
                <h3 class="font-semibold">Adaptive discovery diagnostics</h3>
                <p>Stage: {{ $selectedRun->adaptive_stage ?? 'вЂ”' }}</p>
                @if (\Illuminate\Support\Facades\Schema::hasTable('discovery_source_analyses'))
                    @php($analysis = $selectedRun->sourceAnalysis()->first())
                    <p>Gemini analysis: {{ $analysis?->status ?? 'Not requested' }}</p>
                    @if ($analysis?->error_message)<p class="text-red-700">{{ $analysis->error_message }}</p>@endif
                @endif
                @foreach (($selectedRun->crawl_diagnostics ?? []) as $stage => $diagnostics)
                    <div class="mt-3 rounded border p-3">
                        <h4 class="font-semibold">{{ $stage }}</h4>
                        @foreach (['requests','articles','failed_requests','rss','sitemap','html','http_403','http_404','http_429','other_errors','blocked_robots'] as $metric)
                            <span class="mr-4 inline-block">{{ $metric }}: {{ $diagnostics[$metric] ?? 0 }}</span>
                        @endforeach
                        <details><summary>Last cycle</summary><pre class="overflow-auto whitespace-pre-wrap">{{ json_encode($diagnostics['last_cycle'] ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre></details>
                    </div>
                @endforeach
            </section>

            <div class="border-t border-slate-200 p-5">

                <h3 class="mb-4 font-semibold text-slate-900">
                    Discovered Articles
                    ({{ $selectedRun->sourceArticles->count() }})
                </h3>

                <div class="space-y-3">

                    @forelse ($selectedRun->sourceArticles as $article)

                        <div
                            wire:key="article-{{ $article->id }}"
                            class="rounded-lg border border-slate-200 p-4"
                        >

                            <a
                                href="{{ $article->url }}"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="font-semibold text-indigo-600 hover:underline"
                            >
                                {{ $article->title }}
                            </a>

                            <div class="mt-1 text-xs text-slate-500">
                                {{ $article->published_at }}
                            </div>

                            @if ($article->summary)
                                <p class="mt-2 text-sm text-slate-600">
                                    {{ $article->summary }}
                                </p>
                            @endif

                            <div class="mt-2 break-all text-xs text-slate-400">
                                {{ $article->url }}
                            </div>

                        </div>

                    @empty

                        <p class="text-sm text-slate-500">
                            No articles associated with this run.
                        </p>

                    @endforelse

                </div>

            </div>

            @if ($selectedRun->error_message)

                <div class="border-t border-red-100 bg-red-50 p-5">

                    <h3 class="font-semibold text-red-800">
                        Execution Error
                    </h3>

                    <p class="mt-2 whitespace-pre-wrap break-words text-sm text-red-700">
                        {{ $selectedRun->error_message }}
                    </p>

                </div>

            @endif

        </div>

    @endif

</div>
