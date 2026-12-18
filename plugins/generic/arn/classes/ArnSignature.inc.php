<?php

/**
 * @file plugins/generic/arn/classes/ArnSignature.inc.php
 *
 * Copyright (c) 2026 Aksara Science
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class ArnSignature
 * @brief ARN's webhook signature (pool-api.yaml, "Signing").
 *
 * `ARN-Signature: v1=<hex>` is HMAC-SHA256 over `{ARN-Timestamp}.{raw body}`,
 * keyed with the journal's webhook secret. A signature that doesn't match, or a
 * timestamp more than 300 seconds from this clock, is refused.
 */

class ArnSignature {

	const TOLERANCE_SECONDS = 300;

	public static function sign(string $secret, string $timestamp, string $body): string {
		return 'v1=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
	}

	public static function verify(?string $secret, ?string $timestamp, string $body, ?string $given, int $now): bool {
		if ($secret === null || $secret === '' || $timestamp === null || $given === null) {
			return false;
		}
		if (!ctype_digit($timestamp) || abs($now - (int) $timestamp) > self::TOLERANCE_SECONDS) {
			return false;
		}
		return hash_equals(self::sign($secret, $timestamp, $body), $given);
	}
}
