<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SpamAnvil_Provider_Factory {

	private $encryptor;

	public function __construct( SpamAnvil_Encryptor $encryptor ) {
		$this->encryptor = $encryptor;
	}

	private static $provider_configs = array(
		'openai'      => array(
			'class'         => 'SpamAnvil_OpenAI_Compatible',
			'constant_key'  => 'SPAMANVIL_OPENAI_API_KEY',
			'option_key'    => 'spamanvil_openai_api_key',
			'model_option'  => 'spamanvil_openai_model',
			'default_model' => 'gpt-4o-mini',
		),
		'openrouter'  => array(
			'class'         => 'SpamAnvil_OpenAI_Compatible',
			'constant_key'  => 'SPAMANVIL_OPENROUTER_API_KEY',
			'option_key'    => 'spamanvil_openrouter_api_key',
			'model_option'  => 'spamanvil_openrouter_model',
			// Free only (1.19.0): openrouter/free routes across the free-model pool and,
			// being a router, never goes stale when individual models churn. The paid
			// openrouter/auto fallback that used to follow it is opt-in: a site that
			// believes it runs for free must never be charged without knowing it.
			'default_model' => 'openrouter/free',
		),
		'featherless' => array(
			'class'         => 'SpamAnvil_OpenAI_Compatible',
			'constant_key'  => 'SPAMANVIL_FEATHERLESS_API_KEY',
			'option_key'    => 'spamanvil_featherless_api_key',
			'model_option'  => 'spamanvil_featherless_model',
			'default_model' => 'meta-llama/Meta-Llama-3.1-8B-Instruct',
		),
		'anthropic'   => array(
			'class'         => 'SpamAnvil_Anthropic',
			'constant_key'  => 'SPAMANVIL_ANTHROPIC_API_KEY',
			'option_key'    => 'spamanvil_anthropic_api_key',
			'model_option'  => 'spamanvil_anthropic_model',
			'default_model' => 'claude-sonnet-5',
		),
		'gemini'      => array(
			'class'         => 'SpamAnvil_Gemini',
			'constant_key'  => 'SPAMANVIL_GEMINI_API_KEY',
			'option_key'    => 'spamanvil_gemini_api_key',
			'model_option'  => 'spamanvil_gemini_model',
			'default_model' => 'gemini-2.0-flash',
		),
		'generic'     => array(
			'class'         => 'SpamAnvil_OpenAI_Compatible',
			'constant_key'  => 'SPAMANVIL_GENERIC_API_KEY',
			'option_key'    => 'spamanvil_generic_api_key',
			'model_option'  => 'spamanvil_generic_model',
			'url_option'    => 'spamanvil_generic_api_url',
			'default_model' => '',
		),
	);

	/**
	 * Create a provider instance.
	 *
	 * @param string $provider_slug Provider slug.
	 * @param array  $overrides     Optional overrides: api_key, model, api_url.
	 * @return SpamAnvil_Provider|WP_Error
	 */
	public function create( $provider_slug, $overrides = array() ) {
		if ( ! isset( self::$provider_configs[ $provider_slug ] ) ) {
			return new WP_Error(
				'spamanvil_unknown_provider',
				sprintf(
					/* translators: %s: provider slug */
					__( 'Unknown provider: %s', 'spamanvil' ),
					$provider_slug
				)
			);
		}

		$config = self::$provider_configs[ $provider_slug ];

		// Use override API key if provided, otherwise resolve from constants/DB.
		if ( ! empty( $overrides['api_key'] ) ) {
			$api_key = $overrides['api_key'];
		} else {
			$api_key = $this->resolve_api_key( $config, $provider_slug );
			if ( is_wp_error( $api_key ) ) {
				return $api_key; // Decryption failure — distinct, actionable error.
			}
		}

		if ( empty( $api_key ) ) {
			return new WP_Error(
				'spamanvil_no_api_key',
				sprintf(
					/* translators: %s: provider name */
					__( 'No API key configured for %s', 'spamanvil' ),
					$provider_slug
				)
			);
		}

		// Use override model if provided, otherwise the first entry of the stored
		// model list (the field accepts a comma-separated fallback chain since 1.12.0).
		if ( ! empty( $overrides['model'] ) ) {
			$model = $overrides['model'];
		} else {
			$chain = $this->get_model_chain( $provider_slug );
			$model = ! empty( $chain ) ? $chain[0] : '';
		}

		if ( empty( $model ) ) {
			return new WP_Error(
				'spamanvil_no_model',
				sprintf(
					/* translators: %s: provider name */
					__( 'No model configured for %s', 'spamanvil' ),
					$provider_slug
				)
			);
		}

		// Use override URL if provided, otherwise read from DB.
		$api_url = ! empty( $overrides['api_url'] ) ? $overrides['api_url'] : '';
		if ( empty( $api_url ) && isset( $config['url_option'] ) ) {
			$api_url = get_option( $config['url_option'], '' );
		}

		$class = $config['class'];

		if ( 'SpamAnvil_OpenAI_Compatible' === $class ) {
			return new $class( $api_key, $model, $api_url, $provider_slug );
		}

		return new $class( $api_key, $model, $api_url );
	}

	public function create_with_fallback() {
		$primary = get_option( 'spamanvil_primary_provider', '' );

		if ( ! empty( $primary ) ) {
			$provider = $this->create( $primary );
			if ( ! is_wp_error( $provider ) ) {
				return $provider;
			}
		}

		$fallback = get_option( 'spamanvil_fallback_provider', '' );

		if ( ! empty( $fallback ) ) {
			$provider = $this->create( $fallback );
			if ( ! is_wp_error( $provider ) ) {
				return $provider;
			}
		}

		$fallback2 = get_option( 'spamanvil_fallback2_provider', '' );

		if ( ! empty( $fallback2 ) ) {
			$provider = $this->create( $fallback2 );
			if ( ! is_wp_error( $provider ) ) {
				return $provider;
			}
		}

		return new WP_Error(
			'spamanvil_no_provider',
			__( 'No LLM provider is configured. Please configure a provider in the plugin settings.', 'spamanvil' )
		);
	}

	/**
	 * Get ordered list of configured provider slugs for the fallback chain.
	 *
	 * @return array Provider slugs (primary, fallback, fallback2) — only those that are set.
	 */
	public function get_provider_chain() {
		$slugs = array();
		$seen  = array();

		$keys = array( 'spamanvil_primary_provider', 'spamanvil_fallback_provider', 'spamanvil_fallback2_provider' );

		foreach ( $keys as $key ) {
			$slug = get_option( $key, '' );
			if ( ! empty( $slug ) && ! isset( $seen[ $slug ] ) ) {
				$slugs[]          = $slug;
				$seen[ $slug ]    = true;
			}
		}

		return $slugs;
	}

	/**
	 * Whether a provider in the configured chain has a stored key that can no
	 * longer be decrypted.
	 *
	 * True when a DB-stored (non wp-config) key is present but decrypt() returns ''
	 * — typically because AUTH_SALT rotated since the key was saved. Used to warn the
	 * admin explicitly instead of failing silently with provider='none'.
	 *
	 * Only the primary/fallback chain is checked: a stale key left behind on a
	 * provider that is no longer selected doesn't affect classification, and it
	 * shouldn't keep a sitewide error notice alive (the Providers tab still flags
	 * it inline via has_broken_stored_key()).
	 *
	 * @return bool
	 */
	public function has_undecryptable_key() {
		foreach ( $this->get_provider_chain() as $slug ) {
			if ( $this->has_broken_stored_key( $slug ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a specific provider has a DB-stored key that no longer decrypts.
	 *
	 * @param string $slug Provider slug.
	 * @return bool
	 */
	public function has_broken_stored_key( $slug ) {
		if ( ! isset( self::$provider_configs[ $slug ] ) ) {
			return false;
		}

		$config = self::$provider_configs[ $slug ];

		// Keys defined in wp-config.php are plain constants — never encrypted.
		if ( defined( $config['constant_key'] ) ) {
			return false;
		}

		$encrypted = get_option( $config['option_key'], '' );

		return ! empty( $encrypted ) && '' === $this->encryptor->decrypt( $encrypted );
	}

	private function resolve_api_key( $config, $provider_slug = '' ) {
		// Check wp-config constant first.
		if ( defined( $config['constant_key'] ) ) {
			return constant( $config['constant_key'] );
		}

		// Fall back to encrypted DB value.
		$encrypted = get_option( $config['option_key'], '' );

		if ( empty( $encrypted ) ) {
			return ''; // Genuinely not configured.
		}

		$decrypted = $this->encryptor->decrypt( $encrypted );

		if ( '' === $decrypted ) {
			// A key IS stored but can't be decrypted. Name the provider and the likely
			// cause so the admin can act, instead of a generic one-size-fits-all message:
			// a malformed stored value points at a corrupted option; a well-formed value
			// that fails authentication points at rotated security keys (AUTH_SALT).
			$looks_malformed = ! (bool) base64_decode( preg_replace( '/^g:/', '', $encrypted ), true );
			$cause           = $looks_malformed
				? __( 'the stored value is corrupted', 'spamanvil' )
				: __( 'the site security keys (AUTH_SALT) likely changed since it was saved', 'spamanvil' );

			return new WP_Error(
				'spamanvil_key_decrypt_failed',
				sprintf(
					/* translators: 1: provider slug, 2: probable cause */
					__( 'The stored API key for "%1$s" could not be decrypted — %2$s. Re-enter the API key on the Providers tab, or define it in wp-config.php.', 'spamanvil' ),
					$provider_slug,
					$cause
				)
			);
		}

		return $decrypted;
	}

	/**
	 * Parse a stored model option into an ordered list of model ids.
	 *
	 * The model field accepts a comma- or newline-separated chain (1.12.0), e.g.
	 * "openai/gpt-oss-20b:free, meta-llama/llama-3.3-70b-instruct:free" — models are
	 * tried in order until one answers. Pure, unit-tested.
	 *
	 * @param string $raw Raw option value.
	 * @return array Ordered, de-duplicated list of model ids (possibly empty).
	 */
	public static function parse_model_list( $raw ) {
		$parts  = preg_split( '/[,\n]+/', (string) $raw );
		$models = array();
		foreach ( $parts as $part ) {
			$part = trim( $part );
			if ( '' !== $part && ! in_array( $part, $models, true ) ) {
				$models[] = $part;
			}
			if ( count( $models ) >= 10 ) {
				break; // Sanity cap: a runaway chain would multiply latency and cost per comment (audit N3).
			}
		}
		return $models;
	}

	/**
	 * Ordered model chain configured for a provider (stored list, or the default model).
	 *
	 * @param string $slug Provider slug.
	 * @return array Model ids in the order they should be tried.
	 */
	public function get_model_chain( $slug ) {
		if ( ! isset( self::$provider_configs[ $slug ] ) ) {
			return array();
		}

		$config = self::$provider_configs[ $slug ];
		$models = self::parse_model_list( get_option( $config['model_option'], '' ) );

		if ( empty( $models ) ) {
			// Defaults can be chains too (e.g. OpenRouter's "free, auto" routers).
			$models = self::parse_model_list( $config['default_model'] );
		}

		return $models;
	}

	/**
	 * Whether a WP_Error code denotes a *permanent* configuration problem — one that
	 * retrying can never fix (missing/undecryptable key, no provider or model set).
	 * Transient problems (network, rate limits, provider outages) are NOT listed here.
	 *
	 * Pure, unit-tested: drives the queue's pause behaviour, so a config error must
	 * never burn retry attempts or flood the logs once per item per cycle (1.12.0).
	 *
	 * @param string $code WP_Error code.
	 * @return bool
	 */
	public static function is_permanent_config_error_code( $code ) {
		return in_array(
			(string) $code,
			array(
				'spamanvil_no_api_key',
				'spamanvil_key_decrypt_failed',
				'spamanvil_no_model',
				'spamanvil_unknown_provider',
				'spamanvil_no_provider',
				'spamanvil_config_error',
			),
			true
		);
	}

	/**
	 * Whether a provider error is a rate limit: the provider is up but refusing
	 * requests for now (HTTP 429, or a throttling/quota message in the body).
	 *
	 * A rate limit is not an outage. On OpenRouter's free tier the daily quota
	 * (50 requests on an account that never bought credits) runs out for the rest
	 * of the day, so retrying each item on the normal 1/5/15-minute backoff only
	 * burns its attempts and then emails the moderator about every single comment.
	 * The queue pauses instead — see SpamAnvil_Queue::pause() with $until (1.21.0).
	 *
	 * Pure, unit-tested (tests/unit/RateLimitTest.php).
	 *
	 * @param mixed $error Result from a provider call.
	 * @return bool
	 */
	public static function is_rate_limit_error( $error ) {
		if ( ! is_wp_error( $error ) ) {
			return false;
		}

		$data = $error->get_error_data();
		if ( is_array( $data ) && isset( $data['http_code'] ) && 429 === (int) $data['http_code'] ) {
			return true;
		}

		// Some gateways answer HTTP 200 with the error in the body; others are
		// reached through a proxy that drops the status. Recognize the message.
		return (bool) preg_match(
			'/\bHTTP 429\b|"code"\s*:\s*429\b|rate.?limit|too many requests|resource_exhausted|quota exceeded|exceeded your current quota|requests per (?:minute|day)/i',
			(string) $error->get_error_message()
		);
	}

	/**
	 * When a rate-limited provider is worth asking again.
	 *
	 * Reads, in order: the Retry-After header (seconds or an HTTP date), the
	 * X-RateLimit-Reset header (OpenRouter sends Unix milliseconds, others
	 * seconds), the same reset value echoed inside the error body, and otherwise
	 * $fallback_seconds. The result is clamped to [now + 1 minute, now + 24 hours]: a daily
	 * quota is the longest wait that makes sense, and anything under a minute
	 * would only fail again.
	 *
	 * @param mixed $error   WP_Error from the provider (or a message string).
	 * @param int   $now     Current Unix time.
	 * @param int   $fallback_seconds Seconds to wait when the provider gave no hint.
	 * @return int Unix time.
	 */
	public static function rate_limit_retry_at( $error, $now, $fallback_seconds = 900 ) {
		$now  = (int) $now;
		$data = is_wp_error( $error ) ? $error->get_error_data() : null;
		$data = is_array( $data ) ? $data : array();
		$msg  = is_wp_error( $error ) ? (string) $error->get_error_message() : (string) $error;
		$at   = 0;

		// isset, not empty: "Retry-After: 0" is a real answer (try again now → in a minute).
		if ( isset( $data['retry_after'] ) && '' !== trim( (string) $data['retry_after'] ) ) {
			$retry_after = trim( (string) $data['retry_after'] );
			if ( ctype_digit( $retry_after ) ) {
				$at = $now + (int) $retry_after;
			} else {
				$parsed = strtotime( $retry_after );
				$at     = $parsed ? (int) $parsed : 0;
			}
		}

		if ( ! $at && ! empty( $data['ratelimit_reset'] ) ) {
			$at = self::epoch_from_reset_header( $data['ratelimit_reset'] );
		}

		if ( ! $at && preg_match( '/X-RateLimit-Reset\\\\?"?\s*:\s*\\\\?"?(\d{9,16})/i', $msg, $m ) ) {
			$at = self::epoch_from_reset_header( $m[1] );
		}

		if ( ! $at ) {
			$at = $now + max( 60, (int) $fallback_seconds );
		}

		return (int) max( $now + 60, min( $now + 86400, $at ) );
	}

	/**
	 * A reset header as a Unix time in seconds. Values above 1e11 are taken as
	 * milliseconds (OpenRouter), anything non-numeric as unknown.
	 *
	 * @param mixed $value Header value.
	 * @return int Unix time, or 0.
	 */
	private static function epoch_from_reset_header( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value || ! ctype_digit( $value ) ) {
			return 0;
		}
		$number = (float) $value;
		if ( $number > 1e11 ) {
			$number = $number / 1000;
		}
		return (int) $number;
	}

	/**
	 * What the admin can do about a rate limit, when the message is one we
	 * recognize. The numbers themselves are left to the provider's own message
	 * (shown next to this hint), since they change.
	 *
	 * @param string $message The provider's error message.
	 * @return string Plain text, or '' when there is nothing specific to say.
	 */
	public static function rate_limit_hint( $message ) {
		$message = (string) $message;

		if ( preg_match( '/free-models-per-day|openrouter_free_tier_daily|free model requests per day/i', $message ) ) {
			return __( 'This is OpenRouter\'s daily quota for free models. It is small on an account that has never bought credits and much larger once the account has bought credits at least once (a one-time purchase; the free models stay free, the credits are not spent on them). To raise it, buy credits at openrouter.ai/settings/credits. Alternatively, add a second provider on the Providers tab so comments are classified while OpenRouter is out of quota.', 'spamanvil' );
		}

		if ( preg_match( '/free-models-per-min|per minute/i', $message ) ) {
			return __( 'This is a per-minute limit. It clears on its own within a minute or two; no action needed.', 'spamanvil' );
		}

		return '';
	}

	/**
	 * Whether a custom endpoint would send comments unencrypted over the internet.
	 *
	 * Plain http:// is fine for a model on the same machine or local network (a
	 * common setup for self-hosted models) and a leak anywhere else: the request
	 * carries the API key and every commenter's name, email and text.
	 *
	 * @param string $url Configured endpoint.
	 * @return bool
	 */
	public static function is_insecure_remote_url( $url ) {
		$url = trim( (string) $url );
		if ( 0 !== stripos( $url, 'http://' ) ) {
			return false;
		}

		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$host = trim( $host, '[]' );
		if ( '' === $host || 'localhost' === $host || '.local' === substr( $host, -6 ) || '.localhost' === substr( $host, -10 ) ) {
			return false;
		}

		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			// Private and loopback ranges fail this validation; public addresses pass.
			$public = filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
			return false !== $public;
		}

		return true;
	}

	/**
	 * Fingerprint of the provider configuration the queue depends on.
	 *
	 * Changes whenever the chain, any chained provider's model list, or any stored
	 * key changes — used to auto-resume a paused queue and to gate the max_retries
	 * resurrection cycle (re-trying items only makes sense after the config moved).
	 *
	 * @return string
	 */
	public function get_config_hash() {
		$parts = array();

		foreach ( $this->get_provider_chain() as $slug ) {
			$parts[] = $slug;

			if ( ! isset( self::$provider_configs[ $slug ] ) ) {
				continue;
			}

			$config  = self::$provider_configs[ $slug ];
			$parts[] = (string) get_option( $config['model_option'], $config['default_model'] );
			// The raw encrypted value (not the decrypted key) is enough: re-saving a
			// key re-encrypts with a fresh IV, so the value — and the hash — changes.
			$parts[] = defined( $config['constant_key'] ) ? 'const' : md5( (string) get_option( $config['option_key'], '' ) );
			// A different endpoint is a different model server, even with the same
			// model name and key — its verdicts must not come from the old one's cache.
			if ( isset( $config['url_option'] ) ) {
				$parts[] = (string) get_option( $config['url_option'], '' );
			}
		}

		return md5( implode( '|', $parts ) );
	}

	public static function get_available_providers() {
		return array(
			'openai'      => __( 'OpenAI', 'spamanvil' ),
			'openrouter'  => __( 'OpenRouter', 'spamanvil' ),
			'featherless' => __( 'Featherless.ai', 'spamanvil' ),
			'anthropic'   => __( 'Anthropic Claude', 'spamanvil' ),
			'gemini'      => __( 'Google Gemini', 'spamanvil' ),
			'generic'     => __( 'Generic OpenAI-Compatible', 'spamanvil' ),
		);
	}

	public static function get_provider_config( $slug ) {
		return isset( self::$provider_configs[ $slug ] ) ? self::$provider_configs[ $slug ] : null;
	}

	/**
	 * Whether a provider WP_Error indicates the *model* is unavailable (deprecated,
	 * removed, no endpoints) as opposed to auth, rate-limit or network problems.
	 * Free models — especially on OpenRouter — churn often, so this is common.
	 *
	 * @param mixed $error Result from a provider call.
	 * @return bool
	 */
	public function is_model_unavailable_error( $error ) {
		if ( ! is_wp_error( $error ) ) {
			return false;
		}

		$msg = strtolower( $error->get_error_message() );

		// Deliberately does NOT match auth (401/403), rate-limit (429) or credit errors.
		return (bool) preg_match(
			'/http 404|\b404\b|no endpoints|not a valid model|model not found|model does not exist|unknown model|no such model|invalid model|model[^.]{0,30}unavailable/i',
			$msg
		);
	}

	/**
	 * Pick the first free model from a model list, excluding a given id.
	 *
	 * @param array  $models  Normalized list from parse_models_response().
	 * @param string $exclude Model id to skip (the one that just failed).
	 * @return string A free model id, or '' if none.
	 */
	public function pick_free_model( array $models, $exclude = '' ) {
		foreach ( $models as $m ) {
			if ( empty( $m['free'] ) || empty( $m['id'] ) || $m['id'] === $exclude ) {
				continue;
			}
			if ( ! self::is_plausible_chat_model( $m['id'] ) ) {
				continue;
			}
			return (string) $m['id'];
		}
		return '';
	}

	/**
	 * Whether a model id looks like a general-purpose chat model, i.e. one that could
	 * plausibly answer a classification prompt with JSON.
	 *
	 * A provider's free pool is not all chat models: it carries safety classifiers,
	 * code, embedding, vision, speech and media models. This is not academic —
	 * OpenRouter's `openrouter/free` router sent a real classification to
	 * `nvidia/nemotron-3.5-content-safety:free`, whose entire reply is
	 * "User Safety: safe". Unparseable, so the comment fell through to the paid router.
	 *
	 * Deliberately conservative: it only rejects ids that name a task-specific family,
	 * because a false rejection merely skips one candidate while a false acceptance
	 * burns an API call and a retry cycle. Pure and static, so it is unit-tested
	 * without a WordPress bootstrap.
	 *
	 * @param string $id Model id, e.g. "google/gemma-4-31b-it:free".
	 * @return bool
	 */
	public static function is_plausible_chat_model( $id ) {
		$id = strtolower( trim( (string) $id ) );

		if ( '' === $id ) {
			return false;
		}

		return ! preg_match(
			'/(content-safety|guardrail|\bguard\b|moderation|embed|rerank|whisper|\btts\b|speech|audio|image|video|diffusion|\bclip\b|lyria|-vl\b|vision|\bocr\b|coder?\b)/',
			$id
		);
	}

	/**
	 * Whether a provider error means "your credentials are wrong" rather than
	 * "this model could not answer".
	 *
	 * The setup wizard uses this to stop immediately on a bad key instead of probing
	 * alternative models with a key that can never work. Pure and static.
	 *
	 * @param WP_Error|mixed $error Error returned by a provider.
	 * @return bool
	 */
	public static function is_auth_error( $error ) {
		if ( ! is_wp_error( $error ) ) {
			return false;
		}

		$msg = strtolower( $error->get_error_message() );

		return (bool) preg_match(
			'/http 401|http 403|unauthorized|forbidden|invalid api key|incorrect api key|no api key|api key not valid|authentication/i',
			$msg
		);
	}

	/**
	 * Fetch the provider's live model list and return a free alternative to $exclude_model.
	 *
	 * @param string $slug          Provider slug.
	 * @param string $exclude_model The model that failed.
	 * @param int    $timeout       HTTP timeout for listing the models, in seconds.
	 * @return string A free model id, or '' if none is available.
	 */
	public function find_free_alternative( $slug, $exclude_model, $timeout = 30 ) {
		$provider = $this->create( $slug );

		if ( is_wp_error( $provider ) || ! method_exists( $provider, 'list_models' ) ) {
			return '';
		}

		$models = $provider->list_models( $timeout );
		if ( is_wp_error( $models ) ) {
			return '';
		}

		return $this->pick_free_model( $models, $exclude_model );
	}
}
