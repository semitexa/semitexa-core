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
    public function no_dockerfile_or_another_base_image_is_nothing_to_compare(): void
    {
        self::assertSame(DoctorStatus::Skip, ImagePhpVersionDoctorCheck::verdict(null, '8.4.28')->status);
        self::assertSame(DoctorStatus::Skip, ImagePhpVersionDoctorCheck::verdict("FROM alpine:3.21\n", '8.4.28')->status);
    }
}
