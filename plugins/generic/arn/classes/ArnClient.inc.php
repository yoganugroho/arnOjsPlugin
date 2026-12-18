<?php

/**
 * @file plugins/generic/arn/classes/ArnClient.inc.php
 *
 * Copyright (c) 2026 Aksara Science
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class ArnClient
 * @brief Calls ARN's pool API with the journal's key, through OJS's Guzzle
 * (passed in, so OJS 3.3 and 3.4+ share this class).
 * Errors carry ARN's status and error code, never the key.
 */

class ArnClientError extends Exception {
	public $status;
	public $code_;

	public function __construct(int $status, string $code, string $message) {
		parent::__construct($message);
		$this->status = $status;
		$this->code_ = $code;
	}
}

class ArnClient {

	const DEFAULT_URL = 'https://reviewer.aksara.science/api/v1';

	private $baseUrl;
	private $key;

	/** @var \GuzzleHttp\Client */
	private $http;

	public function __construct(string $baseUrl, string $key, $http) {
		$this->baseUrl = rtrim($baseUrl !== '' ? $baseUrl : self::DEFAULT_URL, '/');
		$this->key = $key;
		$this->http = $http;
	}

	/** GET /ping: the journal the key belongs to. */
	public function ping(): array {
		return $this->get('/ping');
	}

	/** GET /connections/me/events after the cursor, oldest first. */
	public function events(?string $after, int $limit = 100): array {
		$query = ['limit' => $limit];
		if ($after !== null && $after !== '') {
			$query['after'] = $after;
		}
		return $this->get('/connections/me/events', $query);
	}

	private function get(string $path, array $query = []): array {
		try {
			$response = $this->http->request('GET', $this->baseUrl . $path, [
				'headers' => ['Authorization' => 'Bearer ' . $this->key, 'Accept' => 'application/json'],
				'query' => $query,
				'timeout' => 20,
				'http_errors' => false,
			]);
		} catch (Exception $e) {
			// Guzzle's message has the URL but not the headers
			throw new ArnClientError(0, 'unreachable', $e->getMessage());
		}
		$status = $response->getStatusCode();
		$body = json_decode((string) $response->getBody(), true);
		if ($status !== 200 || !is_array($body)) {
			$code = is_array($body) && isset($body['code']) ? (string) $body['code'] : 'http_' . $status;
			$message = is_array($body) && isset($body['message']) ? (string) $body['message'] : 'Aksara Review answered ' . $status;
			throw new ArnClientError($status, $code, $message);
		}
		return $body;
	}
}
