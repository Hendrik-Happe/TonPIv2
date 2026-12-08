<div class="mx-auto max-w-4xl p-4 sm:p-6 lg:p-8" wire:poll.2s="syncFromPlayerState">
    <div class="mb-6 flex items-center justify-between gap-3">
        <div>
            <h1 class="text-2xl font-bold sm:text-3xl">{{ __('Remote Control') }}</h1>
            <p class="mt-1 text-sm text-base-content/60">{{ __('Steuere die Wiedergabe direkt vom Handy oder Browser.') }}</p>
            @if($this->playerState->rfid_chip_present)
                <div class="mt-2 badge badge-success gap-2">
                    <span class="status status-success"></span>
                    {{ __('RFID chip present') }}
                    @if($this->playerState->present_rfid_uid)
                        ({{ $this->playerState->present_rfid_uid }})
                    @endif
                </div>
            @else
                <div class="mt-2 badge badge-ghost gap-2">
                    <span class="status status-neutral"></span>
                    {{ __('No RFID chip present') }}
                </div>
            @endif
        </div>
        @if($this->playerState->status === 'playing')
            <span class="badge badge-success">{{ __('Playing') }}</span>
        @elseif($this->playerState->status === 'paused')
            <span class="badge badge-warning">{{ __('Paused') }}</span>
        @else
            <span class="badge">{{ __('Stopped') }}</span>
        @endif
    </div>

    <div class="card border border-base-300 bg-base-200">
        <div class="card-body p-4 sm:p-6">
            @if($this->currentPlaylist)
                <p class="text-xs uppercase tracking-wide text-base-content/60">{{ __('Now playing') }}</p>
                <p class="text-lg font-semibold sm:text-xl">{{ $this->currentPlaylist->name }}</p>
                <p class="text-sm text-base-content/70">
                    {{ $this->currentTrack?->title ?? __('No track playing') }}
                </p>
            @else
                <p class="text-sm text-base-content/70">{{ __('No playlist selected') }}</p>
            @endif

            <div class="mt-5 flex items-center justify-center gap-3 sm:gap-4">
                <button wire:click="previous" class="btn btn-circle btn-lg sm:btn-xl btn-ghost" aria-label="{{ __('Previous') }}">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12.066 11.2a1 1 0 000 1.6l5.334 4A1 1 0 0019 16V8a1 1 0 00-1.6-.8l-5.333 4zM4.066 11.2a1 1 0 000 1.6l5.334 4A1 1 0 0011 16V8a1 1 0 00-1.6-.8l-5.334 4z" />
                    </svg>
                </button>

                <button wire:click="togglePlayPause" class="btn btn-circle btn-xl sm:btn-xl btn-primary" aria-label="{{ __('Play or pause') }}">
                    @if($this->playerState->status === 'playing')
                        <svg xmlns="http://www.w3.org/2000/svg" class="h-7 w-7" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 9v6m4-6v6m7-3a9 9 0 11-18 0 9 9 0 0118 0z" />
                        </svg>
                    @else
                        <svg xmlns="http://www.w3.org/2000/svg" class="h-7 w-7" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M14.752 11.168l-3.197-2.132A1 1 0 0010 9.87v4.263a1 1 0 001.555.832l3.197-2.132a1 1 0 000-1.664z" />
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                        </svg>
                    @endif
                </button>

                <button wire:click="next" class="btn btn-circle btn-lg sm:btn-xl btn-ghost" aria-label="{{ __('Next') }}">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11.933 12.8a1 1 0 000-1.6L6.6 7.2A1 1 0 005 8v8a1 1 0 001.6.8l5.333-4zM19.933 12.8a1 1 0 000-1.6l-5.333-4A1 1 0 0013 8v8a1 1 0 001.6.8l5.333-4z" />
                    </svg>
                </button>
            </div>

            <div class="mt-6">
                <div class="mb-2 flex items-center justify-between text-sm">
                    <span class="text-base-content/70">{{ __('Volume') }}</span>
                    <span class="font-semibold">{{ $volumePercentage }}%</span>
                </div>
                <input
                    type="range"
                    min="0"
                    max="100"
                    step="1"
                    class="range range-primary range-lg"
                    wire:model.live.debounce.150ms="volumePercentage"
                />
            </div>
        </div>
    </div>

    <div class="mt-6">
        <h2 class="mb-3 text-lg font-semibold">{{ __('Playlists') }}</h2>

        <div class="mb-3 grid grid-cols-1 gap-3 md:grid-cols-3">
            <label class="input input-bordered md:col-span-2">
                <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 opacity-70" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-4.35-4.35m1.85-5.15a7 7 0 11-14 0 7 7 0 0114 0z" />
                </svg>
                <input
                    type="text"
                    class="grow"
                    placeholder="{{ __('Search playlists or tags...') }}"
                    wire:model.live.debounce.300ms="search"
                />
            </label>

            <div class="dropdown dropdown-end w-full" @click.outside="$el.classList.remove('dropdown-open')" @keydown.escape="$el.classList.remove('dropdown-open')">
                <input
                    type="text"
                    class="input input-bordered w-full"
                    placeholder="{{ __('Filter by tags...') }}"
                    wire:model.live="tagSearch"
                    @click="$el.parentElement.classList.add('dropdown-open')"
                />
                <div class="dropdown-content flex flex-col bg-base-100 rounded-box z-[1] w-full shadow border border-base-300">
                    <div class="p-2 border-b border-base-300">
                        @if(empty($tagFilter))
                            <span class="opacity-50 text-sm">{{ __('No tags selected') }}</span>
                        @else
                            <div class="flex flex-wrap gap-1">
                                @foreach($this->availableTags->whereIn('id', $tagFilter) as $tag)
                                    <span class="badge badge-primary gap-1">
                                        {{ $tag->name }}
                                        <button 
                                            wire:click="removeTag({{ $tag->id }})"
                                            class="btn btn-ghost btn-xs"
                                        >
                                            ✕
                                        </button>
                                    </span>
                                @endforeach
                            </div>
                        @endif
                    </div>

                    <ul class="menu p-2 max-h-60 overflow-y-auto">
                        @if($this->filteredTags->isNotEmpty())
                            @foreach($this->filteredTags as $tag)
                                <li>
                                    <label class="flex items-center gap-2">
                                        <input 
                                            type="checkbox"
                                            wire:click="toggleTag({{ $tag->id }})"
                                            @checked(in_array($tag->id, $tagFilter))
                                            class="checkbox checkbox-sm"
                                        />
                                        {{ $tag->name }}
                                    </label>
                                </li>
                            @endforeach
                        @else
                            <li><span class="opacity-50 text-sm">{{ __('No tags found') }}</span></li>
                        @endif
                    </ul>

                    @if(!empty($tagFilter))
                        <div class="border-t border-base-300 p-2">
                            <button wire:click="clearTagFilter()" class="btn btn-sm btn-ghost w-full text-error">
                                {{ __('Clear all filters') }}
                            </button>
                        </div>
                    @endif
                </div>
            </div>
        </div>

        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
            @foreach($this->playlists as $playlist)
                <button
                    wire:click="playPlaylist({{ $playlist->id }})"
                    class="btn h-auto min-h-0 justify-between rounded-box border-base-300 px-4 py-4 text-left normal-case {{ $this->selectedPlaylistId === $playlist->id ? 'btn-primary' : 'btn-outline' }}"
                >
                    <span class="min-w-0 flex-1">
                        <span class="flex items-center gap-3 truncate">
                            @if($playlist->cover_path)
                                <img src="{{ asset('storage/'.$playlist->cover_path) }}" alt="{{ $playlist->name }} cover" class="h-10 w-10 rounded-box bg-base-300/30 object-contain p-0.5" />
                            @endif
                            <span class="truncate">{{ $playlist->name }}</span>
                        </span>
                        @if($playlist->tags->isNotEmpty())
                            <span class="mt-1 flex flex-wrap gap-1">
                                @foreach($playlist->tags->take(3) as $tag)
                                    <span class="badge badge-outline badge-xs">{{ $tag->name }}</span>
                                @endforeach
                            </span>
                        @endif
                    </span>
                    <span class="text-xs opacity-80">{{ $playlist->tracks_count }} {{ __('tracks') }}</span>
                </button>
            @endforeach
        </div>

        <div class="mt-4">
            {{ $this->playlists->links() }}
        </div>
    </div>
</div>
