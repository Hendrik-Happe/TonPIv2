<?php

namespace Tests\Feature\Settings;

use App\Livewire\Settings\Wifi;
use App\Models\User;
use App\Models\WifiNetwork;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Livewire\Livewire;
use Tests\TestCase;

class WifiSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_wifi_settings_page_is_displayed(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('wifi.edit'))
            ->assertOk()
            ->assertSee('Wi-Fi');
    }

    public function test_user_can_create_wifi_network(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(Wifi::class)
            ->set('ssid', 'Home-Network')
            ->set('password', 'secret-pass-123')
            ->set('priority', 10)
            ->set('auto_connect', true)
            ->call('saveNetwork')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('wifi_networks', [
            'ssid' => 'Home-Network',
            'priority' => 10,
            'auto_connect' => true,
        ]);

        $network = WifiNetwork::query()->where('ssid', 'Home-Network')->first();

        $this->assertNotNull($network);
        $this->assertSame('secret-pass-123', $network->password);
    }

    public function test_user_can_update_and_delete_wifi_network(): void
    {
        $this->actingAs(User::factory()->create());

        $network = WifiNetwork::query()->create([
            'ssid' => 'Old-SSID',
            'password' => 'old-pass-123',
            'priority' => 0,
            'auto_connect' => true,
        ]);

        Livewire::test(Wifi::class)
            ->call('editNetwork', $network->id)
            ->set('ssid', 'New-SSID')
            ->set('password', 'new-pass-123')
            ->set('priority', 20)
            ->set('auto_connect', false)
            ->call('saveNetwork')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('wifi_networks', [
            'id' => $network->id,
            'ssid' => 'New-SSID',
            'priority' => 20,
            'auto_connect' => false,
        ]);

        Livewire::test(Wifi::class)
            ->call('deleteNetwork', $network->id);

        $this->assertDatabaseMissing('wifi_networks', [
            'id' => $network->id,
        ]);
    }

    public function test_updating_wifi_network_preserves_password_when_field_is_blank(): void
    {
        $this->actingAs(User::factory()->create());

        $network = WifiNetwork::query()->create([
            'ssid' => 'Old-SSID',
            'password' => 'existing-password',
            'priority' => 0,
            'auto_connect' => true,
        ]);

        Livewire::test(Wifi::class)
            ->call('editNetwork', $network->id)
            ->set('ssid', 'Old-SSID')
            ->set('password', '')
            ->call('saveNetwork')
            ->assertHasNoErrors();

        $network->refresh();

        $this->assertSame('existing-password', $network->password);
    }

    public function test_ssid_is_trimmed_before_validation_and_storage(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(Wifi::class)
            ->set('ssid', '  Home-Network  ')
            ->set('password', '')
            ->call('saveNetwork')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('wifi_networks', [
            'ssid' => 'Home-Network',
        ]);
    }

    public function test_duplicate_ssid_is_rejected_after_trimming(): void
    {
        $this->actingAs(User::factory()->create());

        WifiNetwork::query()->create([
            'ssid' => 'Home-Network',
            'password' => null,
            'priority' => 0,
            'auto_connect' => true,
        ]);

        Livewire::test(Wifi::class)
            ->set('ssid', '  Home-Network  ')
            ->call('saveNetwork')
            ->assertHasErrors(['ssid']);
    }

    public function test_found_ssid_can_be_selected(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(Wifi::class)
            ->call('selectSsid', '  Cafe Wi-Fi  ')
            ->assertSet('ssid', 'Cafe Wi-Fi');
    }

    public function test_user_can_scan_and_view_available_wifi_networks(): void
    {
        Process::fake(function ($process) {
            $command = $process->command;

            if ($command === 'command -v nmcli >/dev/null') {
                return Process::result();
            }

            if ($command === 'nmcli --escape no -t -f ACTIVE,SSID dev wifi') {
                return Process::result("no:\n");
            }

            if ($command === 'nmcli -t -f NAME connection show --active') {
                return Process::result();
            }

            if ($command === 'nmcli --escape no -t -f SSID dev wifi list --rescan auto') {
                return Process::result("Cafe Wi-Fi\nHome\n");
            }

            return Process::result('', 'Unexpected command: '.$command, 1);
        });

        Livewire::test(Wifi::class)
            ->call('scanAvailableNetworks')
            ->assertSet('foundSsids', ['Cafe Wi-Fi', 'Home'])
            ->assertSee('Found Wi-Fi networks')
            ->assertSee('Cafe Wi-Fi')
            ->assertSee('Home');
    }
}
