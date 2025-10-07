<?php
declare(strict_types=1);
namespace llama;

/**
 * Stellt eine Verbindung zu einem OpenAI-kompatiblen llama-server (z. B. /v1/chat/completions) her.
 * Verwaltet Endpoint, API-Key, Modellname und gemeinsame HTTP-Utilities.
 */
final class Connection
{
	/**
	* @template T
	* @param array<array-key,T> $a
	* @psalm-assert array<string,T> $a
	* @psalm-suppress UnusedReturnValue
	*/
	private static function assertStringKeys(array $a): array
	{
		foreach ($a as $k => $_) {
			if (!is_string($k)) {
				throw new \InvalidArgumentException('Array must have only string keys.');
			}
		}
		return $a;
	}

	/** @var string */
	private string $endpoint_url;

	/** @var non-empty-string|null */
	private ?string $api_key;

	/** @var string */
	private string $model_name;

	/** @var int */
	private int $timeout_seconds;

	/**
	 * Konstruktor.
	 *
	 * @param string $endpoint_url		Vollständige URL des Chat-Completions-Endpunkts (z. B. http://localhost:8080/v1/chat/completions)
	 * @param string|null $api_key		Optionaler API-Key (Bearer), null wenn nicht benötigt
	 * @param string $model_name		Modellbezeichnung, die im Request verwendet wird
	 * @param int $timeout_seconds		Timeout in Sekunden für HTTP-Anfragen
	 */
	public function __construct(string $endpoint_url, ?string $api_key, string $model_name, int $timeout_seconds = 60)
	{
		$this->endpoint_url = \rtrim($endpoint_url, '/');
		/** @psalm-suppress RiskyTruthyFalsyComparison */
		$this->api_key = $api_key ?: null;
		$this->model_name = $model_name;
		$this->timeout_seconds = $timeout_seconds;
	}

	/**
	 * Erstellt eine neue Chat-Session mit festem System-Prompt (unveränderlich).
	 *
	 * @param string $system_prompt
	 * @return Session
	 */
	public function createSession(string $system_prompt = ''): Session
	{
		return new Session($this, $system_prompt);
	}

	/**
	 * Liefert die Endpunkt-URL.
	 *
	 * @return string
	 */
	public function getEndpointUrl(): string
	{
		return $this->endpoint_url;
	}

	/**
	 * Liefert den API-Key (oder null).
	 *
	 * @return string|null
	 */
	public function getApiKey(): ?string
	{
		return $this->api_key;
	}

	/**
	 * Liefert den Modellnamen.
	 *
	 * @return string
	 */
	public function getModelName(): string
	{
		return $this->model_name;
	}

	/**
	 * Liefert das HTTP-Timeout in Sekunden.
	 *
	 * @return int
	 */
	public function getTimeoutSeconds(): int
	{
		return $this->timeout_seconds;
	}

	/**
	 * Führt einen JSON-POST aus und gibt die decodierte Antwort zurück.
	 * Wirft Exceptions bei Transport- oder API-Fehlern.
	 *
	 * @param array<string,mixed> $payload
	 * @return array<string,mixed>
	 * @throws \RuntimeException
	 */
	public function postJson(array $payload): array
	{
		$ch = \curl_init();
		if ($ch === false)
		{
			throw new \RuntimeException('cURL konnte nicht initialisiert werden.');
		}

		$headers = [
			'Content-Type: application/json',
		];

		if (is_string($this->api_key))
		{
			$headers[] = 'Authorization: Bearer ' . $this->api_key;
		}

		$payload_json = \json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		if ($payload_json === false)
		{
			throw new \RuntimeException('JSON-Encoding für Request fehlgeschlagen.');
		}

		\curl_setopt_array($ch, [
			CURLOPT_URL => $this->endpoint_url,
			CURLOPT_POST => true,
			CURLOPT_HTTPHEADER => $headers,
			CURLOPT_POSTFIELDS => $payload_json,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT => $this->timeout_seconds,
		]);

		$response_body = \curl_exec($ch);
		if (!is_string($response_body))
		{
			$error = \curl_error($ch);
			$code = \curl_errno($ch);
			\curl_close($ch);
			throw new \RuntimeException('HTTP-Request fehlgeschlagen: ' . $error, $code);
		}

		$http_code = intval(\curl_getinfo($ch, CURLINFO_RESPONSE_CODE));
		\curl_close($ch);

		$data = \json_decode($response_body, true);
		if (!\is_array($data))
		{
			throw new \RuntimeException('Ungültige JSON-Antwort vom Server (HTTP ' . $http_code . ').');
		}
		self::assertStringKeys($data);

		if ($http_code >= 400)
		{
			$message = (isset($data['error']['message']) && is_string($data['error']['message'])) ? ($data['error']['message']) : ('HTTP-Fehler ' . $http_code);
			throw new \RuntimeException('API-Fehler: ' . $message, $http_code);
		}

		return $data;
	}

	/**
	 * Öffnet eine HTTP(S)-Verbindung als lesbaren Stream, der SSE-Chunks liefert.
	 * Der Aufrufer ist für das Auslesen und Schließen zuständig.
	 *
	 * @param array<string,mixed> $payload
	 * @return resource				Lesbarer Stream (SSE, Zeilen beginnend mit "data:")
	 * @throws \RuntimeException
	 */
	public function openEventStream(array $payload)
	{
		$payload_json = \json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		if ($payload_json === false)
		{
			throw new \RuntimeException('JSON-Encoding für Stream-Request fehlgeschlagen.');
		}

		$headers = "Content-Type: application/json\r\n";
		$headers .= "Accept: text/event-stream\r\n";
		if (is_string($this->api_key))
		{
			$headers .= "Authorization: Bearer " . $this->api_key . "\r\n";
		}

		$context = \stream_context_create([
			'http' => [
				'method' => 'POST',
				'header' => $headers,
				'content' => $payload_json,
				'protocol_version' => 1.1,
				'ignore_errors' => true,
			],
			'ssl' => [
				'verify_peer' => true,
				'verify_peer_name' => true,
			],
		]);

		$stream = \fopen($this->endpoint_url, 'rb', false, $context);
		if ($stream === false)
		{
			throw new \RuntimeException('Konnte Streaming-Verbindung nicht öffnen.');
		}

		\stream_set_timeout($stream, $this->timeout_seconds);

		return $stream;
	}
}

/**
 * Repräsentiert eine Chat-Session mit festem System-Prompt und persistenter Verlaufshistorie.
 * Jede Anfrage wird mit der gesamten Historie (System + User + Assistant) an den Server gesendet.
 * Die Historie wird bei Bedarf getrimmt, wobei der System-Prompt erhalten bleibt.
 */
final class Session
{
	/** @var Connection */
	private Connection $connection;

	/** @var string */
	private string $system_prompt;

	/**
	 * Vollständiger Nachrichtenverlauf im OpenAI-kompatiblen Format.
	 * messages[0] ist (falls gesetzt) der System-Prompt.
	 *
	 * @var array<int,array<string,string>>
	 */
	private array $messages;

	/** @var int Maximale Anzahl Nachrichten in der Historie (inkl. System-Prompt). 0 = unbegrenzt */
	private int $max_messages;

	/** @var int Grober Zeichensatz-Budget über alle Inhalte. 0 = unbegrenzt */
	private int $max_history_chars;

	public ?int $max_tokens;
	public ?int $n_predict;
	public ?float $temperature;
	public ?float $top_p;
	public ?bool $cache_prompt;

	/**
	 * Konstruktor (System-Prompt ist danach unveränderlich).
	 *
	 * @param Connection $connection
	 * @param string $system_prompt
	 * @param int $max_messages			Hard-Limit Anzahl Messages (inkl. System). 0 = kein Limit.
	 * @param int $max_history_chars	Grobes Zeichensatzbudget. 0 = kein Limit.
	 */
	public function __construct(Connection $connection, string $system_prompt = '', int $max_messages = 64, int $max_history_chars = 120000, ?int $max_tokens = null, ?int $n_predict = null, ?float $temperature = null, ?float $top_p = null, ?bool $cache_prompt = null)
	{
		$this->connection = $connection;
		$this->system_prompt = $system_prompt;
		$this->messages = [];
		$this->max_messages = max(0, $max_messages);
		$this->max_history_chars = max(0, $max_history_chars);
		$this->max_tokens = $max_tokens;
		$this->n_predict =$n_predict;
		$this->temperature = $temperature;
		$this->top_p = $top_p;
		$this->cache_prompt = $cache_prompt;

		if ($system_prompt !== '')
		{
			$this->messages[] = [
				'role' => 'system',
				'content' => $system_prompt,
			];
		}
	}

	/**
	 * Liefert den (fixen) System-Prompt.
	 *
	 * @return string
	 */
	public function getSystemPrompt(): string
	{
		return $this->system_prompt;
	}

	/**
	 * Liefert eine Kopie der aktuellen Verlaufshistorie.
	 * Änderungen an der Rückgabe beeinflussen die Session nicht.
	 *
	 * @return array<int,array<string,string>>
	 */
	public function getHistory(): array
	{
		return $this->messages;
	}

	/**
	 * Setzt die Historie zurück, behält aber den System-Prompt.
	 *
	 * @return void
	 */
	public function resetHistory(): void
	{
		$this->messages = [];
		if ($this->system_prompt !== '')
		{
			$this->messages[] = [
				'role' => 'system',
				'content' => $this->system_prompt,
			];
		}
	}

	/**
	 * Fügt der Historie manuell eine Assistant-Nachricht hinzu.
	 * Wird u. a. vom ResponseStream beim Abschluss verwendet.
	 *
	 * @param string $assistant_message
	 * @return void
	 */
	public function appendAssistantMessage(string $assistant_message): void
	{
		$this->messages[] = [
			'role' => 'assistant',
			'content' => $assistant_message,
		];
	}

	/**
	 * Konfiguriert das harte Nachrichtenlimit der Historie (inkl. System-Prompt).
	 *
	 * @param int $max_messages		0 = kein Limit
	 * @return void
	 */
	public function setMaxMessages(int $max_messages): void
	{
		$this->max_messages = max(0, $max_messages);
	}

	/**
	 * Konfiguriert das grobe Zeichensatzbudget der Historie.
	 *
	 * @param int $max_history_chars	0 = kein Limit
	 * @return void
	 */
	public function setMaxHistoryChars(int $max_history_chars): void
	{
		$this->max_history_chars = max(0, $max_history_chars);
	}

	/**
	 * Fragt eine vollständige Antwort (nicht-Streaming) ab und gibt den reinen Text zurück.
	 * Die User-Nachricht wird vor dem Request in die Historie aufgenommen; die Assistant-Antwort danach.
	 * Die Historie wird vor dem Absenden getrimmt (System-Prompt bleibt erhalten).
	 *
	 * @param string $user_message
	 * @return string
	 * @throws \RuntimeException
	 */
	public function queryBulk(string $user_message): string
	{
		$this->messages[] = [
			'role' => 'user',
			'content' => $user_message,
		];

		$this->trimHistory();

		try
		{
			$payload = $this->buildChatPayload(false);
			$data = $this->connection->postJson($payload);
		}
		catch (\Throwable $e)
		{
			// Rollback der letzten User-Nachricht, da Request scheiterte
			array_pop($this->messages);
			throw $e;
		}

		$content = (isset($data['choices'][0]['message']['content']) && is_string($data['choices'][0]['message']['content'])) ? $data['choices'][0]['message']['content'] : null;
		if (!\is_string($content))
		{
			$content = (isset($data['choices'][0]['text']) && is_string($data['choices'][0]['text'])) ? $data['choices'][0]['text'] : null;
		}
		if (!\is_string($content))
		{
			array_pop($this->messages);
			throw new \RuntimeException('Antwort ohne Textinhalt erhalten.');
		}

		$this->messages[] = [
			'role' => 'assistant',
			'content' => $content,
		];

		return $content;
	}

	/**
	 * Öffnet einen Streaming-Response (SSE) als ResponseStream.
	 * Die User-Nachricht wird sofort zur Historie hinzugefügt; die Assistant-Antwort
	 * wird vom ResponseStream nach Abschluss automatisch in die Historie übernommen.
	 *
	 * @param string $user_message
	 * @return ResponseStream
	 * @throws \RuntimeException
	 */
	public function queryStream(string $user_message): ResponseStream
	{
		$this->messages[] = [
			'role' => 'user',
			'content' => $user_message,
		];

		$this->trimHistory();

		try
		{
			$payload = $this->buildChatPayload(true);
			$stream = $this->connection->openEventStream($payload);
		}
		catch (\Throwable $e)
		{
			// Rollback der letzten User-Nachricht, da Request scheiterte
			array_pop($this->messages);
			throw $e;
		}

		// ResponseStream sammelt Deltas und schreibt beim Abschluss in die Historie
		return new ResponseStream(
			$stream,
			function (string $final_text): void
			{
				if ($final_text !== '')
				{
					$this->appendAssistantMessage($final_text);
				}
			}
		);
	}

	/**
	 * Baut das Chat-Payload aus der aktuellen Historie.
	 *
	 * @param bool $stream			Ob Streaming aktiviert werden soll
	 * @return array<string,mixed>
	 */
	private function buildChatPayload(bool $stream): array
	{
		$r = [
			'model' => $this->connection->getModelName(),
			'messages' => $this->messages,
			'stream' => $stream
		];

		if(!is_null($this->max_tokens))
			$r["max_tokens"] = $this->max_tokens;
		if(!is_null($this->n_predict))
			$r["n_predict"] = $this->n_predict;
		if(!is_null($this->temperature))
			$r["temperature"] = $this->temperature;
		if(!is_null($this->top_p))
			$r["top_p"] = $this->top_p;
		if(!is_null($this->cache_prompt))
			$r["cache_prompt"] = $this->cache_prompt;

		return $r;
	}

	/**
	 * Trimmt die Historie anhand der konfigurierten Limits, erhält aber immer den System-Prompt.
	 * Entfernt dazu ältere Nachrichten ab Index 1 (älteste zuerst), bis alle Limits eingehalten sind.
	 *
	 * @return void
	 */
	private function trimHistory(): void
	{
		// 1) Max Messages
		if ($this->max_messages > 0)
		{
			while (\count($this->messages) > $this->max_messages)
			{
				// Nie Index 0 (System) entfernen
				if (\count($this->messages) <= 1)
				{
					break;
				}
				\array_splice($this->messages, 1, 1);
			}
		}

		// 2) Rough char budget
		if ($this->max_history_chars > 0)
		{
			$size = $this->estimateHistoryChars();

			while ($size > $this->max_history_chars && \count($this->messages) > 1)
			{
				\array_splice($this->messages, 1, 1);
				$size = $this->estimateHistoryChars();
			}
		}
	}

	/**
	 * Grobe Schätzung der Zeichenzahl der Historie (Role + Content, inkl. Trennzeichen).
	 *
	 * @return int
	 */
	private function estimateHistoryChars(): int
	{
		$total = 0;
		foreach ($this->messages as $msg)
		{
			$total += \strlen($msg['role'] ?? '');
			$total += \strlen($msg['content'] ?? '');
			$total += 8; // einfache Overhead-Pauschale
		}
		return $total;
	}
}

/**
 * Kapselt einen SSE-Streaming-Response:
 * - Bietet Methoden zum Lesen von Deltas (Tokens/Textstücken) in Echtzeit
 * - Sammelt intern alle gelesenen Deltas
 * - Schreibt beim Abschluss (EOF oder [DONE] oder close()/__destruct) die finale Assistant-Antwort
 *   via Callback in die Session-Historie
 */
final class ResponseStream
{
	/** @var resource */
	private $stream;

	/** @var string */
	private string $buffer;

	/** @var callable(string):void */
	private $on_finish;

	/** @var bool */
	private bool $done;

	/**
	 * @param resource $stream					Der zugrunde liegende lesbare Stream (SSE)
	 * @param callable(string):void $on_finish	Callback, das mit dem finalen Text aufgerufen wird
	 */
	public function __construct($stream, callable $on_finish)
	{
		$this->stream = $stream;
		$this->buffer = '';
		$this->on_finish = $on_finish;
		$this->done = false;
	}

	/**
	 * Liefert den zugrunde liegenden Stream (für Low-Level-Zugriff).
	 *
	 * @return resource
	 */
	public function getResource()
	{
		return $this->stream;
	}

	/**
	 * Liest die nächste Delta-Textportion aus dem SSE-Strom und gibt sie zurück.
	 * Gibt null zurück, wenn aktuell kein Delta verfügbar ist (z. B. nur Leerzeilen) oder EOF erreicht wurde.
	 * Erkennt automatisch "[DONE]" und markiert den Stream als abgeschlossen.
	 *
	 * @return string|null
	 */
	public function readDelta(): ?string
	{
		if ($this->done)
			return null;

		while (!\feof($this->stream))
		{
			$line = \fgets($this->stream);
			if ($line === false)
			{
				// keine weiteren Daten im Moment
				return null;
			}

			$line = \trim($line);
			if ($line === '')
				continue;

			if (\stripos($line, 'data:') === 0)
			{
				$json_str = \ltrim(\substr($line, 5));
				if ($json_str === '[DONE]')
				{
					$this->close();
					return null;
				}

				/** @psalm-suppress MixedAssignment */
				$evt = \json_decode($json_str, true);
				$delta = $evt['choices'][0]['delta']['content'] ?? '';
				if(!is_string($delta))
					throw new \Exception("delta is not a string");

				if ($delta !== '')
				{
					$this->buffer .= $delta;
					return $delta;
				}
				// sonst weiter lesen
			}
			// nicht relevante Zeilen (event:, id:, retry:) werden ignoriert
		}

		// EOF
		$this->close();
		return null;
	}

	/**
	 * Liest so lange, bis keine neuen Deltas mehr verfügbar sind, und gibt
	 * die kumulierte Anzahl der gelesenen Zeichen in diesem Aufruf zurück.
	 *
	 * @return int
	 */
	public function pump(): int
	{
		$count = 0;
		while (true)
		{
			$delta = $this->readDelta();
			if ($delta === null)
				break;
			$count += \strlen($delta);
		}
		return $count;
	}

	/**
	 * Gibt den bislang gesammelten Assistant-Text zurück (non-destructive).
	 *
	 * @return string
	 */
	public function getCollectedText(): string
	{
		return $this->buffer;
	}

	/**
	 * Schließt den Stream (falls offen) und schreibt das Ergebnis in die Session-Historie (via Callback).
	 *
	 * @return void
	 */
	public function close(): void
	{
		if ($this->done)
			return;

		/** @psalm-suppress InvalidPropertyAssignmentValue */
		@\fclose($this->stream);

		$this->done = true;

		$final_text = $this->buffer;

		try
		{
			($this->on_finish)($final_text);
		}
		catch (\Throwable $e)
		{
			// Fehler beim Persistieren sollen das Schließen nicht verhindern
		}
	}

	/**
	 * Stellt sicher, dass bei Garbage Collection der Abschluss durchgeführt wird.
	 */
	public function __destruct()
	{
		$this->close();
	}
}
