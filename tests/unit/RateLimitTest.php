<?php
/**
 * Unit tests for the rate-limit handling (1.21.0): telling a rate limit (the
 * provider is up but the account is out of quota) from an outage, and reading
 * when the provider says it is worth asking again.
 *
 * Background: with OpenRouter's free-tier daily quota exhausted, every comment
 * failed three times in six minutes, was parked as max_retries and sent the
 * moderator one "awaiting moderation" email each — which looked like SpamAnvil
 * approving spam. The queue now pauses until the reset instead.
 */

use PHPUnit\Framework\TestCase;

class RateLimitTest extends TestCase {

	/**
	 * The exact message a user pasted in the support forum (OpenRouter, 2026-10-23),
	 * as SpamAnvil_Provider::analyze() formats it (status + first 500 body bytes).
	 */
	const OPENROUTER_DAILY = 'API returned HTTP 429: {"error":{"message":"Rate limit exceeded: free-models-per-day. Add 10 credits to unlock 1000 free model requests per day","code":429,"metadata":{"headers":{"X-RateLimit-Limit":"50","X-RateLimit-Remaining":"0","X-RateLimit-Reset":"1792800000000"},"limit_source":"openrouter_free_tier_daily","remedy_hint":"Wait for the daily reset (see X-RateLimit-Reset), or purchase credits to raise your free-model daily limit.","provider_name":null,"previous_errors":[{"code":429,"message":"Rate limit exceeded: fr';

	// ---- is_rate_limit_error() ----

	public function test_http_429_in_error_data_is_a_rate_limit() {
		$error = new WP_Error( 'spamanvil_api_error', 'API returned HTTP 429: {}', array( 'http_code' => 429 ) );
		$this->assertTrue( SpamAnvil_Provider_Factory::is_rate_limit_error( $error ) );
	}

	public function test_openrouter_daily_quota_message_is_a_rate_limit_even_without_data() {
		// Errors raised from a 200 body (parse_response_body) carry no http_code.
		$error = new WP_Error( 'spamanvil_api_error', self::OPENROUTER_DAILY );
		$this->assertTrue( SpamAnvil_Provider_Factory::is_rate_limit_error( $error ) );
	}

	public function test_gemini_and_generic_throttle_messages_are_rate_limits() {
		foreach ( array(
			'API returned HTTP 429: {"error":{"code":429,"message":"You exceeded your current quota","status":"RESOURCE_EXHAUSTED"}}',
			'Too Many Requests',
			'Rate limit exceeded: free-models-per-min',
		) as $message ) {
			$this->assertTrue(
				SpamAnvil_Provider_Factory::is_rate_limit_error( new WP_Error( 'spamanvil_api_error', $message ) ),
				"'$message' should be a rate limit"
			);
		}
	}

	public function test_other_failures_are_not_rate_limits() {
		foreach ( array(
			array( 'spamanvil_api_error', 'API returned HTTP 401: {"error":{"message":"Invalid API key"}}', array( 'http_code' => 401 ) ),
			array( 'spamanvil_api_error', 'API returned HTTP 402: {"error":{"message":"Insufficient credits"}}', array( 'http_code' => 402 ) ),
			array( 'spamanvil_api_error', 'API returned HTTP 404: No endpoints found for some/model', array( 'http_code' => 404 ) ),
			array( 'spamanvil_api_error', 'API returned HTTP 500: upstream error', array( 'http_code' => 500 ) ),
			array( 'http_request_failed', 'cURL error 28: Operation timed out', '' ),
			array( 'spamanvil_parse_error', 'Could not parse a score from the response', '' ),
			array( 'spamanvil_no_api_key', 'No API key configured for openrouter', '' ),
		) as $case ) {
			$this->assertFalse(
				SpamAnvil_Provider_Factory::is_rate_limit_error( new WP_Error( $case[0], $case[1], $case[2] ) ),
				"'{$case[1]}' should NOT be a rate limit"
			);
		}
		$this->assertFalse( SpamAnvil_Provider_Factory::is_rate_limit_error( array( 'score' => 10 ) ) );
		$this->assertFalse( SpamAnvil_Provider_Factory::is_rate_limit_error( null ) );
	}

	// ---- rate_limit_retry_at() ----

	public function test_reset_inside_the_body_is_read_as_milliseconds() {
		// 1792800000000 ms = 2026-10-24 00:00:00 UTC; "now" is 10 hours earlier.
		$now   = 1792800000 - 10 * 3600;
		$error = new WP_Error( 'spamanvil_api_error', self::OPENROUTER_DAILY );
		$this->assertSame( 1792800000, SpamAnvil_Provider_Factory::rate_limit_retry_at( $error, $now ) );
	}

	public function test_retry_after_header_in_seconds_wins() {
		$now   = 1700000000;
		$error = new WP_Error( 'spamanvil_api_error', self::OPENROUTER_DAILY, array(
			'http_code'       => 429,
			'retry_after'     => '120',
			'ratelimit_reset' => '1792800000000',
		) );
		$this->assertSame( $now + 120, SpamAnvil_Provider_Factory::rate_limit_retry_at( $error, $now ) );
	}

	public function test_retry_after_as_http_date_is_parsed() {
		$now   = 1700000000; // 2023-11-14 22:13:20 UTC
		$error = new WP_Error( 'spamanvil_api_error', 'HTTP 429', array(
			'http_code'   => 429,
			'retry_after' => 'Tue, 14 Nov 2023 22:30:00 GMT',
		) );
		$this->assertSame( 1700001000, SpamAnvil_Provider_Factory::rate_limit_retry_at( $error, $now ) );
	}

	public function test_reset_header_in_seconds_is_used_as_is() {
		$now   = 1700000000;
		$error = new WP_Error( 'spamanvil_api_error', 'HTTP 429', array(
			'http_code'       => 429,
			'ratelimit_reset' => (string) ( $now + 3000 ),
		) );
		$this->assertSame( $now + 3000, SpamAnvil_Provider_Factory::rate_limit_retry_at( $error, $now ) );
	}

	public function test_no_hint_means_the_default_wait() {
		$now   = 1700000000;
		$error = new WP_Error( 'spamanvil_api_error', 'Too Many Requests', array( 'http_code' => 429 ) );
		$this->assertSame( $now + 900, SpamAnvil_Provider_Factory::rate_limit_retry_at( $error, $now ) );
		$this->assertSame( $now + 300, SpamAnvil_Provider_Factory::rate_limit_retry_at( $error, $now, 300 ) );
	}

	public function test_wait_is_clamped_between_one_minute_and_one_day() {
		$now = 1700000000;

		// A reset in the past (clock skew, or the header lied): try again in a minute, not now.
		$past = new WP_Error( 'spamanvil_api_error', 'HTTP 429', array( 'http_code' => 429, 'retry_after' => '0' ) );
		$this->assertSame( $now + 60, SpamAnvil_Provider_Factory::rate_limit_retry_at( $past, $now ) );

		$stale = new WP_Error( 'spamanvil_api_error', 'HTTP 429', array( 'http_code' => 429, 'ratelimit_reset' => (string) ( $now - 5000 ) ) );
		$this->assertSame( $now + 60, SpamAnvil_Provider_Factory::rate_limit_retry_at( $stale, $now ) );

		// A reset a week away: a daily quota is the longest wait that makes sense.
		$far = new WP_Error( 'spamanvil_api_error', 'HTTP 429', array( 'http_code' => 429, 'retry_after' => (string) ( 7 * 86400 ) ) );
		$this->assertSame( $now + 86400, SpamAnvil_Provider_Factory::rate_limit_retry_at( $far, $now ) );

		// Garbage headers fall back to the default.
		$junk = new WP_Error( 'spamanvil_api_error', 'HTTP 429', array( 'http_code' => 429, 'retry_after' => 'soon', 'ratelimit_reset' => 'n/a' ) );
		$this->assertSame( $now + 900, SpamAnvil_Provider_Factory::rate_limit_retry_at( $junk, $now ) );
	}

	// ---- rate_limit_hint() ----

	public function test_openrouter_daily_limit_gets_the_credits_hint() {
		$hint = SpamAnvil_Provider_Factory::rate_limit_hint( self::OPENROUTER_DAILY );
		$this->assertStringContainsString( 'daily quota', $hint );
		$this->assertStringContainsString( 'credits', $hint );
		$this->assertStringContainsString( 'second provider', $hint );
	}

	public function test_per_minute_limit_says_no_action_needed() {
		$this->assertStringContainsString( 'no action needed', SpamAnvil_Provider_Factory::rate_limit_hint( 'Rate limit exceeded: free-models-per-min' ) );
	}

	public function test_unknown_rate_limit_has_no_hint() {
		$this->assertSame( '', SpamAnvil_Provider_Factory::rate_limit_hint( 'Too Many Requests' ) );
	}
}
