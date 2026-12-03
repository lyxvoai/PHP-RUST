<?php

declare(strict_types=1);

namespace Lyxvo\Tests\Security;

use Lyxvo\Security\Password;
use Lyxvo\Security\PhpVersionGuard;
use PHPUnit\Framework\TestCase;

final class PhpVersionGuardTest extends TestCase
{
    public function testPatchedVersionPasses(): void
    {
        self::assertSame([], PhpVersionGuard::check('8.6.2', ['8.6' => '8.6.2']));
    }

    public function testMissingPatchIsReported(): void
    {
        $problems = PhpVersionGuard::check('8.6.0', ['8.6' => '8.6.1']);
        self::assertCount(1, $problems);
        self::assertStringContainsString('8.6.1', $problems[0]);
    }

    public function testOldBranchAndPreReleaseAreReported(): void
    {
        self::assertNotEmpty(PhpVersionGuard::check('8.5.13'));
        self::assertNotEmpty(PhpVersionGuard::check('8.7.0-dev', []));
    }

    public function testPasswordHashing(): void
    {
        $hash = Password::hash('correct horse');
        self::assertTrue(Password::verify('correct horse', $hash));
        self::assertFalse(Password::verify('wrong', $hash));
        self::assertFalse(Password::needsRehash($hash));
    }
}
