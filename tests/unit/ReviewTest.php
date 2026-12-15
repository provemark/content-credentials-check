<?php

declare(strict_types=1);

namespace C2paCheck\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-022: a resource marked as reviewed.
 */
#[Group('SPEC-022')]
final class ReviewTest extends TestCase
{
    private const PLUGIN = __DIR__ . '/../../plugin/c2pa_check';
    private const SHA = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    public static function setUpBeforeClass(): void
    {
        require_once self::PLUGIN . '/include/review.php';
    }

    /**
     * A row as the database gives it.
     *
     * @param array<string, mixed> $with
     * @return array<string, mixed>
     */
    private static function row(array $with = []): array
    {
        return $with + [
            'ref' => '9', 'status' => 'valid', 'pstatus' => 'done', 'file_sha256' => self::SHA,
            'findings' => self::findings(['location', 'file'], ['rights', 'file'], ['rights', 'manifest']),
            'geo_lat' => null, 'geo_long' => null,
        ];
    }

    /** @param array{string, string} ...$found */
    private static function findings(array ...$found): string
    {
        return (string) json_encode(array_map(
            static fn (array $f): array => ['category' => $f[0], 'where' => $f[1], 'item' => 'x'],
            $found
        ));
    }

    /**
     * The mark that a review of $row stores, as the database gives it back.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function mark(array $row): array
    {
        $state = c2pa_check_review_state($row);
        self::assertNotNull($state);
        return ['resource' => '9', 'map_copied' => $state['map_copied'] ? '1' : '0',
            'reviewed_by' => '1', 'reviewed_at' => '2026-12-11 12:00:00'] + $state;
    }

    // --- what is reviewed ---

    #[Test]
    public function ac3TheStateOfAResource(): void
    {
        self::assertSame([
            'file_sha256' => self::SHA,
            'places' => 'location:file;rights:file+manifest',
            'map_copied' => false,
            'verdict' => 'valid',
        ], c2pa_check_review_state(self::row()));
        $copied = c2pa_check_review_state(self::row(['geo_lat' => '1.0', 'geo_long' => '2.0']));
        self::assertTrue($copied['map_copied'] ?? null);
    }

    #[Test]
    public function ac1WhatTheReportDoesNotListHasNoState(): void
    {
        foreach (['valid', 'trusted', 'none', 'unsupported'] as $status) {
            self::assertNull(c2pa_check_review_state(self::row(['status' => $status, 'findings' => '[]'])), $status);
        }
        foreach (['invalid', 'expired', 'error'] as $status) {
            $state = c2pa_check_review_state(self::row(['status' => $status, 'findings' => '[]']));
            self::assertNotNull($state);
            self::assertSame($status, $state['verdict']);
            self::assertSame('', $state['places']);
        }
    }

    #[Test]
    public function ac1WithoutAUsableSha256ThereIsNoState(): void
    {
        foreach ([null, '', 'abc', 12, self::SHA . 'a', strtoupper(self::SHA), self::SHA . "\n"] as $sha) {
            self::assertNull(c2pa_check_review_state(self::row(['file_sha256' => $sha])));
        }
        $row = self::row();
        unset($row['file_sha256']);
        self::assertNull(c2pa_check_review_state($row));
    }

    #[Test]
    public function ac3FindingsThatCannotBeReadAreAnError(): void
    {
        self::assertSame('error', c2pa_check_review_state(self::row(['findings' => '{broken']))['verdict'] ?? null);
    }

    // --- AC3 ---

    /** @return iterable<string, array{bool, array<string, mixed>, array<string, mixed>}> */
    public static function changes(): iterable
    {
        yield 'the same' => [true, [], []];
        yield 'a: another file' => [false, [], ['file_sha256' => str_repeat('b', 64)]];
        yield 'b: another kind' => [false, [], ['findings' => self::findings(
            ['location', 'file'],
            ['rights', 'file'],
            ['rights', 'manifest'],
            ['contact', 'file']
        )]];
        yield 'b: another place' => [false, [], ['findings' => self::findings(
            ['location', 'file'],
            ['location', 'manifest'],
            ['rights', 'file'],
            ['rights', 'manifest']
        )]];
        yield 'b: one gone, another come' => [false, [], ['findings' => self::findings(
            ['location', 'manifest'],
            ['rights', 'file']
        )]];
        yield 'b: the first finding' => [false, ['status' => 'invalid', 'findings' => '[]'], ['status' => 'invalid']];
        yield 'c: map position copied' => [false, [], ['geo_lat' => '1', 'geo_long' => '2']];
        yield 'c: copied before too' => [
            true, ['geo_lat' => '1', 'geo_long' => '2'], ['geo_lat' => '3', 'geo_long' => '4'],
        ];
        yield 'c: no longer copied' => [true, ['geo_lat' => '1', 'geo_long' => '2'], []];
        yield 'd: no longer verifies' => [false, [], ['status' => 'invalid']];
        yield 'd: now an error' => [false, [], ['status' => 'error']];
        yield 'd: from one to the other' => [false, ['status' => 'invalid'], ['status' => 'error']];
        yield 'd: it did not verify before' => [true, ['status' => 'invalid'], ['status' => 'invalid']];
        yield 'verifies now' => [true, ['status' => 'invalid'], ['status' => 'valid']];
        yield 'expired since' => [true, [], ['status' => 'expired']];
        yield 'trusted since' => [true, [], ['status' => 'trusted']];
        yield 'a place gone' => [true, [], ['findings' => self::findings(['location', 'file'], ['rights', 'file'])]];
        yield 'a kind gone' => [true, [], ['findings' => self::findings(['rights', 'manifest'])]];
        yield 'another order' => [true, [], ['findings' => self::findings(
            ['rights', 'manifest'],
            ['rights', 'file'],
            ['location', 'file']
        )]];
    }

    /**
     * @param array<string, mixed> $then
     * @param array<string, mixed> $now
     */
    #[Test]
    #[DataProvider('changes')]
    public function ac3WhetherTheMarkStillCounts(bool $counts, array $then, array $now): void
    {
        $state = c2pa_check_review_state(self::row($now));
        self::assertNotNull($state);
        self::assertSame($counts, c2pa_check_review_counts(self::mark(self::row($then)), $state));
    }

    #[Test]
    public function ac3AMarkThatCannotBeReadDoesNotCount(): void
    {
        $state = c2pa_check_review_state(self::row());
        self::assertNotNull($state);
        $mark = self::mark(self::row());
        foreach (['file_sha256', 'places', 'map_copied', 'verdict'] as $key) {
            foreach ([null, [], 'x'] as $bad) {
                if ($key === 'verdict' && $bad === 'x') {
                    continue; // any other verdict than "invalid" and "error" is the same here
                }
                $now = $key === 'map_copied' ? ['map_copied' => true] + $state : $state;
                self::assertFalse(c2pa_check_review_counts([$key => $bad] + $mark, $now), $key);
            }
            $without = $mark;
            unset($without[$key]);
            self::assertFalse(c2pa_check_review_counts($without, $state), "without $key");
        }
        self::assertFalse(c2pa_check_review_counts([], $state));
    }

    #[Test]
    public function ac8TheTable(): void
    {
        self::assertSame([
            'resource,int(11),NO,PRI,,',
            'file_sha256,char(64),NO,,,',
            'places,text,NO,,,',
            'map_copied,tinyint(1),NO,,0,',
            'verdict,varchar(20),NO,,,',
            'reviewed_by,int(11),NO,,,',
            'reviewed_at,datetime,NO,,,',
            'together,int(11),NO,,1,', // SPEC-033
        ], @file(self::PLUGIN . '/dbstruct/table_c2pa_check_review.txt', FILE_IGNORE_NEW_LINES));
    }
}
