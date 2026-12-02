<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Server;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Server\ImagePhpVersionDoctorCheck;
use Semitexa\Core\Support\DoctorStatus;

/**
 * tk-images-never-take-security-releases, PR 2: the scaffold pins the PHP
 * patch now, but `bin/semitexa update` replaces the Dockerfile without
 * rebuilding, so a project runs the old PHP until someone restarts the server.
 * The doctor says so; it never builds.
 */
final class ImagePhpVersionDoctorCheckTest extends TestCase
{
    private const PINNED = "# comment\nFROM php:8.4.28-cli-alpine\nRUN apk add git\n";

    #[Test]
    public function the_pinned_release_running_passes(): void
    {
        $result = ImagePhpVersionDoctorCheck::verdict(self::PINNED, '8.4.28');

        self::assertSame(DoctorStatus::Pass, $result->status);
    }

    #[Test]
    public function an_image_built_before_the_pin_moved_says_rebuild(): void
    {
        $result = ImagePhpVersionDoctorCheck::verdict(self::PINNED, '8.4.11');

        self::assertSame(DoctorStatus::Warn, $result->status);
        self::assertStringContainsString('PHP 8.4.11', $result->message);
        self::assertStringContainsString('pins 8.4.28', $result->message);
        self::assertSame(ImagePhpVersionDoctorCheck::REBUILD, $result->hint);
    }

    #[Test]
    public function a_dockerfile_that_names_no_patch_is_the_bug_itself(): void
    {
        $result = ImagePhpVersionDoctorCheck::verdict("FROM php:8.4-cli-alpine\n", '8.4.28');

        self::assertSame(DoctorStatus::Warn, $result->status);
        self::assertStringContainsString('php:8.4-cli-alpine', $result->message);
        self::assertStringContainsString('bin/semitexa update', (string) $result->hint);
        // Read on prod 02.12: the hint said "... Then Rebuild the image".
        self::assertStringContainsString('was edited), then rebuild the image: bin/semitexa server:restart', (string) $result->hint);
    }

    #[Test]
    public function a_platform_flag_before_the_image_is_read_through(): void
    {
        $result = ImagePhpVersionDoctorCheck::verdict("FROM --platform=linux/amd64 php:8.4.28-cli-alpine AS base\n", '8.4.11');

        self::assertSame(DoctorStatus::Warn, $result->status);
        self::assertStringContainsString('pins 8.4.28', $result->message);
    }

    #[Test]
    public function a_bare_version_tag_is_pinned_too(): void
    {
        self::assertSame(DoctorStatus::Pass, ImagePhpVersionDoctorCheck::verdict("FROM php:8.4.28\n", '8.4.28')->status);
    }

    #[Test]
    public function a_digest_after_the_pinned_tag_is_still_the_pin(): void
    {
        // CodeRabbit, core#284.
        self::assertSame(DoctorStatus::Pass, ImagePhpVersionDoctorCheck::verdict("FROM php:8.4.28@sha256:" . str_repeat('a', 64) . "\n", '8.4.28')->status);
        self::assertSame(DoctorStatus::Pass, ImagePhpVersionDoctorCheck::verdict("FROM php:8.4.28-cli-alpine@sha256:" . str_repeat('b', 64) . "\n", '8.4.28')->status);
        self::assertSame(DoctorStatus::Warn, ImagePhpVersionDoctorCheck::verdict("FROM php:8.4@sha256:" . str_repeat('c', 64) . "\n", '8.4.28')->status, 'a digest does not name a patch');
    }

    #[Test]
    public function a_dockerfile_that_cannot_be_read_fails_rather_than_skips(): void
    {
        // CodeRabbit, core#284: a gate that cannot read a file must fail.
        $file = (string) tempnam(sys_get_temp_dir(), 'dockerfile-');
        file_put_contents($file, "FROM php:8.4.28-cli-alpine\n");
        try {
            $result = ImagePhpVersionDoctorCheck::forFile($file, '8.4.28', static fn (string $path): false => false);
            self::assertSame(DoctorStatus::Fail, $result->status, $result->message);
            self::assertStringContainsString('cannot be read', $result->message);

            self::assertSame(DoctorStatus::Pass, ImagePhpVersionDoctorCheck::forFile($file, '8.4.28')->status, 'read from disk');
            self::assertSame(DoctorStatus::Skip, ImagePhpVersionDoctorCheck::forFile($file . '-absent', '8.4.28')->status, 'absent is not unreadable');
        } finally {
            unlink($file);
        }
    }

    #[Test]
    public function no_dockerfile_or_another_base_image_is_nothing_to_compare(): void
    {
        self::assertSame(DoctorStatus::Skip, ImagePhpVersionDoctorCheck::verdict(null, '8.4.28')->status);
        self::assertSame(DoctorStatus::Skip, ImagePhpVersionDoctorCheck::verdict("FROM alpine:3.21\n", '8.4.28')->status);
    }
}
