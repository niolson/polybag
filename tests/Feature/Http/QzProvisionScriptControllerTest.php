<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('redirects unauthenticated requests to login', function (): void {
    $this->get(route('qz.provision-script', 'windows'))
        ->assertRedirect('/login');
});

it('serves the Windows script with the site URL baked in', function (): void {
    $this->actingAs(User::factory()->create());

    $response = $this->get(route('qz.provision-script', 'windows'));

    $response->assertOk()
        ->assertHeader('Content-Disposition', 'attachment; filename="install-qz-cert.ps1"');

    $body = $response->getContent();
    expect($body)->toContain('$Url = "'.url('/').'"')
        ->and($body)->not->toContain('__POLYBAG_URL__')
        // Windows PowerShell needs CRLF line endings.
        ->and($body)->toContain("\r\n")
        ->and($body)->not->toContain('Add-Type')
        // Guard validates URL shape, not the placeholder literal — otherwise baking
        // rewrites the guard too and it always trips. Regression for that bug.
        ->and($body)->toContain("-notmatch '^https?://'")
        ->and($body)->not->toContain('$Url -eq "'.url('/').'"')
        // Trust anchor via override.crt, which survives QZ Tray upgrades; an
        // upgrade drops authcert.override from qz-tray.properties, so the script
        // must not depend on it or edit that file.
        ->and($body)->toContain('Join-Path $QzDir "override.crt"')
        ->and($body)->not->toContain('authcert.override=')
        ->and($body)->not->toContain('qz-tray.properties"')
        // Copied, not moved, so the file takes the install directory's permissions.
        ->and($body)->toContain('Copy-Item -Path $certPath -Destination $overrideCrt')
        // Restart stops every process running from the QZ install directory (not
        // just one named qz-tray), waits for it to exit, then starts QZ Tray as the
        // signed-in user. Regression for the restart that left the old copy running.
        ->and($body)->not->toContain('Get-Process -Name "qz-tray"')
        ->and($body)->toContain('$_.Path.StartsWith($qzRoot')
        ->and($body)->toContain('Wait-Process')
        ->and($body)->toContain('Start-Process -FilePath "explorer.exe"');
});

it('serves the unix script with the site URL baked in', function (): void {
    $this->actingAs(User::factory()->create());

    $response = $this->get(route('qz.provision-script', 'unix'));

    $response->assertOk()
        ->assertHeader('Content-Disposition', 'attachment; filename="install-qz-cert.sh"');

    $body = $response->getContent();
    expect($body)->toContain(url('/'))
        ->and($body)->not->toContain('__POLYBAG_URL__')
        // Guard validates URL shape, not the placeholder literal (see windows test).
        ->and($body)->toContain('=~ ^https?://')
        ->and($body)->not->toContain('"$URL" == "'.url('/').'"')
        ->and($body)->toContain('OVERRIDE_CRT="${CONFIG_DIR}/override.crt"')
        ->and($body)->not->toContain('authcert.override=');
});

it('serves a self-elevating Windows launcher with the embedded script and URL', function (): void {
    $this->actingAs(User::factory()->create());

    $response = $this->get(route('qz.provision-script', 'windows-cmd'));

    $response->assertOk()
        ->assertHeader('Content-Disposition', 'attachment; filename="install-qz-cert.cmd"');

    $body = $response->getContent();

    // Batch header self-elevates and the skip count matches the header line count.
    expect($body)->toContain('Start-Process -Verb RunAs')
        ->and($body)->toContain('Select-Object -Skip 6')
        // Embedded PowerShell payload, with the URL baked in.
        ->and($body)->toContain('Join-Path $QzDir "override.crt"')
        ->and($body)->toContain(url('/'))
        ->and($body)->not->toContain('__POLYBAG_URL__')
        ->and($body)->not->toContain('__SKIP__');
});

it('ignores a spoofed Host header and bakes in the configured app URL', function (): void {
    config(['app.url' => 'https://real.polybag.app']);
    $this->actingAs(User::factory()->create());

    $response = $this->get(route('qz.provision-script', 'unix'), [
        'Host' => 'evil-attacker-host.example',
    ]);

    $body = $response->assertOk()->getContent();
    expect($body)->toContain('https://real.polybag.app')
        ->and($body)->not->toContain('evil-attacker-host.example');
});

it('returns 404 for an unknown platform', function (): void {
    $this->actingAs(User::factory()->create());

    $this->get(route('qz.provision-script', 'solaris'))
        ->assertNotFound();
});
