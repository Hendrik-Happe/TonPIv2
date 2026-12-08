<?php

namespace App\Livewire;

use App\Actions\Player\PlayPlaylist;
use App\Actions\Player\PreviousTrack;
use App\Actions\Player\SetRepeatMode;
use App\Actions\Player\SetVolume;
use App\Actions\Player\SkipTrack;
use App\Actions\Player\TogglePlayPause;
use App\Models\Playlist;
use App\Services\PlayerManager;
use Livewire\Attributes\Computed;
use Livewire\Component;

class Player extends Component
{
    public ?int $selectedPlaylistId = null;

    public int $volumePercentage = 100;

    public function mount(): void
    {
        $this->syncFromPlayerState();
    }

    public function syncFromPlayerState(): void
    {
        $state = app(PlayerManager::class)->getState();

        $this->selectedPlaylistId = $state->current_playlist_id;
        $this->volumePercentage = (int) ($state->volume_percentage ?? 100);
    }

    #[Computed]
    public function playerState()
    {
        return app(PlayerManager::class)->getState();
    }

    #[Computed]
    public function playlists()
    {
        return Playlist::with('tracks')->get();
    }

    #[Computed]
    public function currentTrack()
    {
        return $this->playerState->currentTrack;
    }

    #[Computed]
    public function currentPlaylist()
    {
        return $this->playerState->currentPlaylist;
    }

    public function playPlaylist(int $playlistId): void
    {
        $playlist = Playlist::find($playlistId);

        if ($playlist) {
            app(PlayPlaylist::class)->execute($playlist);
            $this->selectedPlaylistId = $playlistId;
        }
    }

    public function togglePlayPause(): void
    {
        app(TogglePlayPause::class)->execute();
    }

    public function next(): void
    {
        app(SkipTrack::class)->execute();
    }

    public function previous(): void
    {
        app(PreviousTrack::class)->execute();
    }

    public function setRepeatMode(string $mode): void
    {
        app(SetRepeatMode::class)->execute($mode);
    }

    public function updatedVolumePercentage(int|string $value): void
    {
        app(SetVolume::class)->execute((int) $value);
    }

    public function volumeUp(): void
    {
        $this->adjustVolume(max(1, (int) config('gpio.volume_step', 5)));
    }

    public function volumeDown(): void
    {
        $this->adjustVolume(-max(1, (int) config('gpio.volume_step', 5)));
    }

    private function adjustVolume(int $step): void
    {
        $currentVolume = (int) (app(PlayerManager::class)->getState()->volume_percentage ?? 100);
        $this->volumePercentage = max(0, min(100, $currentVolume + $step));

        app(SetVolume::class)->execute($this->volumePercentage);
    }

    public function render()
    {
        return view('livewire.player');
    }
}
