<?php

use App\Models\GenerationProfile;
use App\Models\Source;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Component;

new class extends Component
{
    public GenerationProfile $profile;

    public string $name = '';

    public string $source_mode = 'all';
    public array $source_ids = [];
    public string $source_search = '';

    public int $freshness_minutes = 10080;
    public int $target_markets_per_run = 10;

    public string $status = 'draft';
    public string $notes = '';

    /*
    |--------------------------------------------------------------------------
    | Load existing profile
    |--------------------------------------------------------------------------
    */

    public function mount(GenerationProfile $profile): void
    {
        $this->profile = $profile->load('sources');

        $this->name = $this->profile->name;

        $this->source_ids = $this->profile
            ->sources
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->all();

        /*
         * Empty generation_profile_sources means:
         * use all active sources.
         */
        $this->source_mode = empty($this->source_ids)
            ? 'all'
            : 'selected';

        $this->freshness_minutes =
            (int) $this->profile->freshness_minutes;

        $this->target_markets_per_run =
            (int) $this->profile->target_markets_per_run;

        $this->status = $this->profile->status;

        $this->notes = $this->profile->notes ?? '';
    }

    /*
    |--------------------------------------------------------------------------
    | Source mode
    |--------------------------------------------------------------------------
    */

    public function updatedSourceMode(): void
    {
        if ($this->source_mode === 'all') {
            $this->source_ids = [];
            $this->source_search = '';
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Source search
    |--------------------------------------------------------------------------
    |
    | Search starts after 2 characters and returns at most 20 records.
    |
    */

    public function getSourceResultsProperty()
    {
        $search = trim($this->source_search);

        if (
            $this->source_mode !== 'selected'
            || mb_strlen($search) < 2
        ) {
            return collect();
        }

        return Source::query()
            ->where(function ($query) use ($search) {
                $query
                    ->where(
                        'name',
                        'like',
                        '%' . $search . '%'
                    )
                    ->orWhere(
                        'domain',
                        'like',
                        '%' . $search . '%'
                    );
            })
            ->orderBy('name')
            ->limit(20)
            ->get();
    }

    /*
    |--------------------------------------------------------------------------
    | Selected sources
    |--------------------------------------------------------------------------
    */

    public function getSelectedSourcesProperty()
    {
        if (empty($this->source_ids)) {
            return collect();
        }

        return Source::query()
            ->whereIn('id', $this->source_ids)
            ->orderBy('name')
            ->get();
    }

    public function removeSource(int $sourceId): void
    {
        $this->source_ids = array_values(
            array_filter(
                $this->source_ids,
                fn ($id) => (int) $id !== $sourceId
            )
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Update profile
    |--------------------------------------------------------------------------
    */

    public function update()
    {
        $validated = $this->validate([
            'name' => [
                'required',
                'string',
                'max:150',
            ],

            'source_mode' => [
                'required',
                Rule::in([
                    'all',
                    'selected',
                ]),
            ],

            'source_ids' => [
                Rule::requiredIf(
                    $this->source_mode === 'selected'
                ),
                'array',
            ],

            'source_ids.*' => [
                'integer',
                Rule::exists('sources', 'id'),
            ],

            'freshness_minutes' => [
                'required',
                'integer',
                Rule::in([
                    60,
                    360,
                    720,
                    1440,
                    2880,
                    4320,
                    10080,
                ]),
            ],

            'target_markets_per_run' => [
                'required',
                'integer',
                'min:1',
                'max:1000',
            ],

            'status' => [
                'required',
                Rule::in([
                    'draft',
                    'active',
                    'disabled',
                ]),
            ],

            'notes' => [
                'nullable',
                'string',
                'max:10000',
            ],
        ]);

        DB::transaction(function () use ($validated) {

            /*
             * Main generation profile
             */

            $this->profile->update([
                'name' => trim($validated['name']),

                'status' =>
                    $validated['status'],

                'target_markets_per_run' =>
                    $validated['target_markets_per_run'],

                'freshness_minutes' =>
                    $validated['freshness_minutes'],

                'notes' =>
                    filled($validated['notes'] ?? null)
                        ? trim($validated['notes'])
                        : null,
            ]);

            /*
             * Sources
             *
             * Empty pivot means:
             * All active sources.
             */

            if ($validated['source_mode'] === 'selected') {
                $this->profile
                    ->sources()
                    ->sync(
                        $validated['source_ids']
                    );
            } else {
                $this->profile
                    ->sources()
                    ->sync([]);
            }
        });

        session()->flash(
            'success',
            "Generation profile \"{$this->profile->name}\" updated successfully."
        );

        return $this->redirectRoute(
            'admin.generation-profiles.index',
            navigate: true
        );
    }
};
?>

<div>
    <div class="mb-8">
        <a
            href="{{ route('admin.generation-profiles.index') }}"
            class="text-sm text-gray-500 hover:text-gray-900"
        >
            &larr; Back to Generation Profiles
        </a>

        <h1 class="mt-3 text-3xl font-bold">
            Edit Generation Profile
        </h1>

        <p class="mt-2 text-gray-500">
            Update sources and generation settings.
            Categories, geography and languages are automatically
            inherited from sources when generation starts.
        </p>
    </div>

    @include('components.admin.generation-profiles._form')
</div>
