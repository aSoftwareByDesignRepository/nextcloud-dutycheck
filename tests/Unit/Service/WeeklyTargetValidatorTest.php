<?php

declare(strict_types=1);

namespace OCA\DutyCheck\Tests\Unit\Service;

use OCA\DutyCheck\Service\RosterService;
use PHPUnit\Framework\TestCase;

/**
 * FM-01 (Weekly Plan Overview): the flat weekly target accepts hours in
 * (0, 168] with step 0.5 and stores minutes; empty/null clears to NULL
 * ("no target", never 0). Everything else is WEEKLY_TARGET_RANGE.
 */
final class WeeklyTargetValidatorTest extends TestCase
{
	/** @return array<string,mixed> */
	public static function validCases(): array
	{
		return [
			'int 30' => [30, 1800],
			'string 30' => ['30', 1800],
			'float 30.5' => [30.5, 1830],
			'string 30.5' => ['30.5', 1830],
			'min step 0.5' => [0.5, 30],
			'max 168' => [168, 10080],
			'padded string' => ['  40  ', 2400],
		];
	}

	/**
	 * @dataProvider validCases
	 */
	public function testValidHoursConvertToMinutes(mixed $raw, int $expected): void
	{
		self::assertSame($expected, RosterService::weeklyTargetMinutesFromHours($raw));
	}

	/** @return array<string,mixed> */
	public static function clearCases(): array
	{
		return [
			'null' => [null],
			'empty string' => [''],
			'whitespace string' => ['   '],
		];
	}

	/**
	 * @dataProvider clearCases
	 */
	public function testEmptyClearsToNull(mixed $raw): void
	{
		self::assertNull(RosterService::weeklyTargetMinutesFromHours($raw));
	}

	/** @return array<string,mixed> */
	public static function invalidCases(): array
	{
		return [
			'zero' => [0],
			'zero string' => ['0'],
			'negative' => [-5],
			'negative string' => ['-5'],
			'over max 200' => [200],
			'over max 168.5' => [168.5],
			'below step 0.25' => [0.25],
			'fraction 30.25' => ['30.25'],
			'text' => ['abc'],
			'bool true' => [true],
			'bool false' => [false],
			'array' => [[30]],
			'inf' => [INF],
		];
	}

	/**
	 * @dataProvider invalidCases
	 */
	public function testInvalidThrowsWeeklyTargetRange(mixed $raw): void
	{
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('WEEKLY_TARGET_RANGE');
		RosterService::weeklyTargetMinutesFromHours($raw);
	}
}
