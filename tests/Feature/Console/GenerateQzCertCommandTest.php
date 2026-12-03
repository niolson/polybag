<?php

use Illuminate\Support\Facades\File;

beforeEach(function (): void {
    $this->qzTempRoot = sys_get_temp_dir().'/qz-cert-test-'.bin2hex(random_bytes(6));
    File::makeDirectory($this->qzTempRoot.'/storage', 0775, true);
    File::makeDirectory($this->qzTempRoot.'/public', 0775, true);

    $this->originalStoragePath = $this->app->storagePath();
    $this->originalPublicPath = $this->app->publicPath();
    $this->app->useStoragePath($this->qzTempRoot.'/storage');
    $this->app->usePublicPath($this->qzTempRoot.'/public');
});

afterEach(function (): void {
    $this->app->useStoragePath($this->originalStoragePath);
    $this->app->usePublicPath($this->originalPublicPath);
    File::deleteDirectory($this->qzTempRoot);
});

it('generates a 4096-bit RSA key and a matching certificate for the domain', function (): void {
    $this->artisan('app:generate-qz-cert', ['domain' => 'shipping.example.com', '--force' => true])
        ->assertSuccessful();

    $privateKeyPem = file_get_contents($this->qzTempRoot.'/storage/app/private/qz-private-key.pem');
    $certificatePem = file_get_contents($this->qzTempRoot.'/public/qz-certificate.pem');

    $keyDetails = openssl_pkey_get_details(openssl_pkey_get_private($privateKeyPem));
    expect($keyDetails['type'])->toBe(OPENSSL_KEYTYPE_RSA)
        ->and($keyDetails['bits'])->toBe(4096);

    $certificate = openssl_x509_parse($certificatePem);
    expect($certificate['subject']['CN'])->toBe('shipping.example.com')
        ->and(openssl_x509_check_private_key($certificatePem, $privateKeyPem))->toBeTrue();
});
