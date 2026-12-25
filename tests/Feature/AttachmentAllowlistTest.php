<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Magna\MessageLite\Exceptions\AttachmentException;
use Magna\MessageLite\Services\AttachmentService;
use Magna\Testing\PluginTestCase;

uses(PluginTestCase::class);

beforeEach(function (): void {
    $this->enablePlugin('magna-cms/message-lite');
});

function assertAcceptable(UploadedFile $file): void
{
    $method = new ReflectionMethod(AttachmentService::class, 'assertAcceptable');
    $method->invoke(app(AttachmentService::class), $file);
}

it('falls back to the default allowlist when the configured one is empty', function (): void {
    config(['message-lite.attachments.mime_allowlist' => []]);

    $script = UploadedFile::fake()->createWithContent('payload.html', '<script>alert(1)</script>');

    expect(fn () => assertAcceptable($script))->toThrow(AttachmentException::class);
});

it('still accepts an ordinary image under the default allowlist', function (): void {
    config(['message-lite.attachments.mime_allowlist' => []]);

    assertAcceptable(UploadedFile::fake()->image('photo.png', 20, 20));

    expect(true)->toBeTrue();
});
