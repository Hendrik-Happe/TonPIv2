<?php

namespace App\Services;

use App\Jobs\PlayTrack;
use App\Models\PlayerState;
use App\Models\Playlist;
use App\Models\Track;
use Illuminate\Support\Facades\Cache;

class PlayerManager
{
    private const DEAD_PROCESS_GRACE_SECONDS = 15;

    private const PLAYBACK_LOCK_KEY = 'tonpi-player-playback';

    private PlayerState $state;

    private string $fifoPath;

    public function __construct(private PlaybackEventLogger $eventLogger)
    {
        $this->state = PlayerState::global();
        $this->fifoPath = config('player.player.fifo_path');
        $this->ensureFifoExists();
        $this->applyVolumeFromState();
    }

    /**
     * Apply the saved player volume to the system mixer on startup.
     */
    public function applyVolumeFromState(): void
    {
        $this->state = $this->state->fresh();
        $volume = max(0, min(100, (int) ($this->state->volume_percentage ?? 100)));

        $this->setVolume($volume);
    }

    /**
     * Start playing a new playlist from the beginning.
     */
    public function playPlaylist(
        Playlist $playlist,
        string $source = 'system',
        ?string $trigger = null,
        ?string $rfidUid = null,
    ): void {
        $this->withPlaybackLock(function () use ($playlist, $source, $trigger, $rfidUid): void {
            $this->playPlaylistUnlocked($playlist, $source, $trigger, $rfidUid);
        });
    }

    private function playPlaylistUnlocked(
        Playlist $playlist,
        string $source,
        ?string $trigger,
        ?string $rfidUid,
    ): void {
        $this->stopUnlocked($source, $trigger, false);

        $tracks = $playlist->tracks()->orderBy('track_number')->get();

        if ($tracks->isEmpty()) {
            return;
        }

        $this->state->update([
            'current_playlist_id' => $playlist->id,
            'current_track_id' => null,
            'current_position' => 0,
            'status' => 'stopped',
            'restart_on_next' => false,
        ]);

        $this->playTrackAtPositionUnlocked(0);

        $this->eventLogger->log(
            action: 'started',
            source: $source,
            playlistId: $playlist->id,
            rfidUid: $rfidUid,
            trigger: $trigger,
        );
    }

    /**
     * Play track at specific position in current playlist.
     */
    public function playTrackAtPosition(int $position): void
    {
        $this->withPlaybackLock(function () use ($position): void {
            $this->playTrackAtPositionUnlocked($position);
        });
    }

    private function playTrackAtPositionUnlocked(int $position): void
    {
        $playlist = $this->state->currentPlaylist;

        if (! $playlist) {
            return;
        }

        $tracks = $playlist->tracks()->orderBy('track_number')->get();

        if (! isset($tracks[$position])) {
            // End of playlist reached
            $this->handlePlaylistEnd();

            return;
        }

        $track = $tracks[$position];

        $this->killCurrentMplayerProcess();

        $this->state->update([
            'current_track_id' => $track->id,
            'current_position' => $position,
            'status' => 'playing',
            'restart_on_next' => false,
        ]);

        // Dispatch job to play the track
        PlayTrack::dispatch($track);
    }

    /**
     * Pause the current track.
     */
    public function pause(
        string $source = 'system',
        ?string $trigger = null,
        ?string $rfidUid = null,
    ): void {
        $this->withPlaybackLock(function () use ($source, $trigger, $rfidUid): void {
            $this->pauseUnlocked($source, $trigger, $rfidUid);
        });
    }

    private function pauseUnlocked(
        string $source,
        ?string $trigger,
        ?string $rfidUid,
    ): void {
        $this->state = $this->state->fresh();
        $isRemoteStream = $this->isCurrentTrackRemoteStream();

        if (! $this->state->isPlaying()) {
            return;
        }

        if ($isRemoteStream) {
            $this->killCurrentMplayerProcess();
        } elseif ($this->isMplayerProcessRunning()) {
            $this->sendCommandToFifo('pause');
        }

        $this->state->update(['status' => 'paused']);

        $this->eventLogger->log(
            action: 'paused',
            source: $source,
            playlistId: $this->state->current_playlist_id,
            trackId: $this->state->current_track_id,
            rfidUid: $rfidUid,
            trigger: $trigger,
        );
    }

    /**
     * Resume the current track.
     */
    public function resume(
        string $source = 'system',
        ?string $trigger = null,
        ?string $rfidUid = null,
    ): void {
        $this->withPlaybackLock(function () use ($source, $trigger, $rfidUid): void {
            $this->resumeUnlocked($source, $trigger, $rfidUid);
        });
    }

    private function resumeUnlocked(
        string $source,
        ?string $trigger,
        ?string $rfidUid,
    ): void {
        $this->state = $this->state->fresh();
        $isRemoteStream = $this->isCurrentTrackRemoteStream();

        if (! $this->state->isPaused()) {
            return;
        }

        if (! $isRemoteStream && $this->isMplayerProcessRunning()) {
            $this->sendCommandToFifo('pause');
            $this->state->update(['status' => 'playing']);

            $this->eventLogger->log(
                action: 'resumed',
                source: $source,
                playlistId: $this->state->current_playlist_id,
                trackId: $this->state->current_track_id,
                rfidUid: $rfidUid,
                trigger: $trigger,
            );

            return;
        }

        $this->playTrackAtPositionUnlocked($this->state->current_position);

        $this->eventLogger->log(
            action: 'resumed',
            source: $source,
            playlistId: $this->state->current_playlist_id,
            trackId: $this->state->current_track_id,
            rfidUid: $rfidUid,
            trigger: $trigger,
            context: ['mode' => 'restart-current-track'],
        );
    }

    /**
     * Toggle between play and pause.
     * If stopped, resume from the current position or start the stored playlist from the beginning.
     */
    public function togglePlayPause(
        string $source = 'system',
        ?string $trigger = null,
        ?string $rfidUid = null,
    ): void {
        $this->withPlaybackLock(function () use ($source, $trigger, $rfidUid): void {
            $this->togglePlayPauseUnlocked($source, $trigger, $rfidUid);
        });
    }

    private function togglePlayPauseUnlocked(
        string $source,
        ?string $trigger,
        ?string $rfidUid,
    ): void {
        $this->state = $this->state->fresh();
        if ($this->state->isPlaying()) {
            $this->pauseUnlocked($source, $trigger, $rfidUid);
        } elseif ($this->state->isPaused()) {
            $this->resumeUnlocked($source, $trigger, $rfidUid);
        } elseif ($this->state->isStopped()) {
            // When stopped, try to resume the saved playlist from the beginning
            $playlist = $this->state->currentPlaylist;

            if ($playlist) {
                $this->playPlaylistUnlocked($playlist, $source, $trigger, $rfidUid);
            }
        }
    }

    /**
     * Skip to the next track.
     */
    public function next(
        string $source = 'system',
        ?string $trigger = null,
        ?string $rfidUid = null,
    ): void {
        $this->withPlaybackLock(function () use ($source, $trigger, $rfidUid): void {
            $this->nextUnlocked($source, $trigger, $rfidUid);
        });
    }

    private function nextUnlocked(
        string $source,
        ?string $trigger,
        ?string $rfidUid,
    ): void {
        $this->state = $this->state->fresh();

        if (! $this->state->current_playlist_id) {
            return;
        }

        $playlist = $this->state->currentPlaylist;

        if (! $playlist) {
            return;
        }

        $tracks = $playlist->tracks()->orderBy('track_number')->get();

        if ($tracks->isEmpty()) {
            return;
        }

        $currentPosition = (int) $this->state->current_position;

        if ($this->state->isPaused() && (bool) $this->state->restart_on_next) {
            $this->playTrackAtPositionUnlocked(0);
        } elseif (isset($tracks[$currentPosition + 1])) {
            $this->playTrackAtPositionUnlocked($currentPosition + 1);
        } elseif ($this->state->repeat_mode === 'all') {
            $this->playTrackAtPositionUnlocked(0);
        } else {
            if ($this->state->isPlaying()) {
                if ($this->isMplayerProcessRunning()) {
                    $this->sendCommandToFifo('pause');
                }
            }

            $this->state->update([
                'status' => 'paused',
                'restart_on_next' => false,
            ]);
        }

        $this->eventLogger->log(
            action: 'next',
            source: $source,
            playlistId: $this->state->current_playlist_id,
            trackId: $this->state->current_track_id,
            rfidUid: $rfidUid,
            trigger: $trigger,
        );
    }

    /**
     * Go to the previous track.
     */
    public function previous(
        string $source = 'system',
        ?string $trigger = null,
        ?string $rfidUid = null,
    ): void {
        $this->withPlaybackLock(function () use ($source, $trigger, $rfidUid): void {
            $this->previousUnlocked($source, $trigger, $rfidUid);
        });
    }

    private function previousUnlocked(
        string $source,
        ?string $trigger,
        ?string $rfidUid,
    ): void {
        $this->state = $this->state->fresh();

        if (! $this->state->current_playlist_id) {
            return;
        }

        $currentPosition = (int) $this->state->current_position;

        if ($currentPosition > 0) {
            $this->playTrackAtPositionUnlocked($currentPosition - 1);
        } else {
            if ($this->state->isPlaying()) {
                if ($this->isMplayerProcessRunning()) {
                    $this->sendCommandToFifo('pause');
                }
            }

            $this->state->update([
                'status' => 'paused',
                'current_position' => 0,
                'restart_on_next' => true,
            ]);
        }

        $this->eventLogger->log(
            action: 'previous',
            source: $source,
            playlistId: $this->state->current_playlist_id,
            trackId: $this->state->current_track_id,
            rfidUid: $rfidUid,
            trigger: $trigger,
        );
    }

    /**
     * Stop playback completely.
     */
    public function stop(
        string $source = 'system',
        ?string $trigger = null,
        bool $shouldLog = true,
        ?string $rfidUid = null,
    ): void {
        $this->withPlaybackLock(function () use ($source, $trigger, $shouldLog, $rfidUid): void {
            $this->stopUnlocked($source, $trigger, $shouldLog, $rfidUid);
        });
    }

    private function stopUnlocked(
        string $source,
        ?string $trigger,
        bool $shouldLog,
        ?string $rfidUid = null,
    ): void {
        $playlistId = $this->state->current_playlist_id;
        $trackId = $this->state->current_track_id;

        $this->killCurrentMplayerProcess();

        $this->state->update([
            'status' => 'stopped',
            'mplayer_pid' => null,
            'expected_pid' => null,
            'restart_on_next' => false,
        ]);

        if ($shouldLog) {
            $this->eventLogger->log(
                action: 'stopped',
                source: $source,
                playlistId: $playlistId,
                trackId: $trackId,
                rfidUid: $rfidUid,
                trigger: $trigger,
            );
        }
    }

    /**
     * Set repeat mode.
     */
    public function setRepeatMode(string $mode): void
    {
        if (in_array($mode, ['none', 'one', 'all'])) {
            $this->state->update(['repeat_mode' => $mode]);
        }
    }

    /**
     * Set playback volume via system mixer.
     */
    public function setVolume(int $percentage): void
    {
        $normalizedPercentage = max(0, min(100, $percentage));
        $systemVolume = $this->mapPlayerToSystemVolume($normalizedPercentage);

        $this->state->update([
            'volume_percentage' => $normalizedPercentage,
        ]);

        shell_exec(sprintf("amixer -M set 'PCM' %d%% 2>/dev/null", $systemVolume));
    }

    /**
     * Handle what happens when a track finishes playing.
     */
    public function onTrackFinished(int $pid = 0): void
    {
        $this->withPlaybackLock(function () use ($pid): void {
            $this->onTrackFinishedUnlocked($pid);
        });
    }

    private function onTrackFinishedUnlocked(int $pid): void
    {
        $freshState = $this->state->fresh();

        // Ignore if this is not the expected process (e.g. process was killed intentionally)
        if ($pid > 0 && $freshState->expected_pid !== $pid) {
            \Log::info('Ignoring track-finished from stale PID', [
                'received_pid' => $pid,
                'expected_pid' => $freshState->expected_pid,
            ]);

            return;
        }

        \Log::info('Track finished handler called', [
            'current_position' => $freshState->current_position,
            'repeat_mode' => $freshState->repeat_mode,
        ]);

        // Refresh state for latest values
        $this->state = $freshState;

        $repeatMode = $this->state->repeat_mode;

        if ($repeatMode === 'one') {
            \Log::info('Repeating current track');
            $this->playTrackAtPositionUnlocked($this->state->current_position);
        } elseif ($repeatMode === 'all' || $repeatMode === 'none') {
            \Log::info('Moving to next track');
            $this->nextUnlocked('system', 'track-finished', null);
        }
    }

    /**
     * Get current player state.
     */
    public function getState(): PlayerState
    {
        $state = $this->state->fresh();

        $hasKnownProcess = $state->mplayer_pid !== null || $state->expected_pid !== null;

        if (in_array($state->status, ['playing', 'paused'], true) && $hasKnownProcess && ! $this->isMplayerProcessRunningForState($state)) {
            // Natural track ends are handled by the monitor process; only reset after a grace period (crash).
            $deadSince = Cache::add('player.dead_since', now()->timestamp, 60)
                ? now()->timestamp
                : (int) Cache::get('player.dead_since', now()->timestamp);

            if (now()->timestamp - $deadSince < self::DEAD_PROCESS_GRACE_SECONDS) {
                return $state;
            }

            Cache::forget('player.dead_since');

            $state->update([
                'status' => 'stopped',
                'current_track_id' => null,
                'mplayer_pid' => null,
                'expected_pid' => null,
            ]);

            return $state->fresh();
        }

        return $state;
    }

    /**
     * Register mplayer process ID.
     */
    public function registerMplayerPid(int $pid): void
    {
        Cache::forget('player.dead_since');

        $this->state->update([
            'mplayer_pid' => $pid,
            'expected_pid' => $pid,
        ]);
    }

    /**
     * Handle end of playlist based on repeat mode.
     */
    private function handlePlaylistEnd(): void
    {
        if ($this->state->repeat_mode === 'all') {
            // Start from beginning
            $this->playTrackAtPositionUnlocked(0);
        } else {
            // Stop playback
            $this->state->update(['status' => 'stopped']);
        }
    }

    /**
     * Stop every player process before starting a queued track.
     * The caller must hold the playback lock.
     */
    public function terminateAllPlayerProcesses(): void
    {
        shell_exec('pkill -9 mplayer 2>/dev/null');
        shell_exec('pkill -9 ffplay 2>/dev/null');
        usleep(100000);
    }

    private function withPlaybackLock(callable $callback): mixed
    {
        $lock = Cache::lock(self::PLAYBACK_LOCK_KEY, 40);

        if (! $lock->block(10)) {
            \Log::warning('Player action skipped because playback lock timed out.');

            return null;
        }

        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }

    /**
     * Send command to mplayer via FIFO.
     */
    private function sendCommandToFifo(string $command): void
    {
        if (file_exists($this->fifoPath)) {
            file_put_contents($this->fifoPath, $command."\n");
        }
    }

    private function isCurrentTrackRemoteStream(): bool
    {
        $track = $this->state->currentTrack;

        if ($track === null) {
            return false;
        }

        return filter_var($track->file_path, FILTER_VALIDATE_URL) !== false;
    }

    /**
     * Kill current mplayer process if running.
     */
    private function killCurrentMplayerProcess(): void
    {
        $pid = $this->state->mplayer_pid;

        // Immediately clear expected_pid so any pending monitor callbacks are ignored
        $this->state->update([
            'mplayer_pid' => null,
            'expected_pid' => null,
        ]);

        if ($pid) {
            // Graceful SIGTERM to the specific PID – does not block, works cross-user via /proc check
            shell_exec("kill -TERM {$pid} 2>/dev/null");
            usleep(150000);
        }
    }

    /**
     * Check if the current mplayer process is still running.
     * Uses /proc filesystem instead of posix_kill so it works across different users.
     */
    private function isMplayerProcessRunning(): bool
    {
        return $this->isMplayerProcessRunningForState($this->state);
    }

    private function isMplayerProcessRunningForState(PlayerState $state): bool
    {
        if (! $state->mplayer_pid) {
            return false;
        }

        return file_exists('/proc/'.$state->mplayer_pid);
    }

    /**
     * Ensure FIFO exists.
     */
    private function ensureFifoExists(): void
    {
        if (! file_exists($this->fifoPath)) {
            posix_mkfifo($this->fifoPath, 0666);
        }
    }

    /**
     * Map app volume (0-100) to configured system range.
     */
    private function mapPlayerToSystemVolume(int $percentage): int
    {
        $configuredMin = (int) config('player.player.min_volume', 20);
        $configuredMax = (int) config('player.player.max_volume', 100);

        $minVolume = min($configuredMin, $configuredMax);
        $maxVolume = max($configuredMin, $configuredMax);

        return (int) round($minVolume + (($maxVolume - $minVolume) * ($percentage / 100)));
    }
}
