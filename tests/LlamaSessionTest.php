<?php
declare(strict_types=1);

require_once("../llama.php");

use PHPUnit\Framework\TestCase;
use llama\Connection;
use llama\Session;
use llama\ResponseStream;

/**
 * @psalm-suppress UnusedClass
 * @psalm-suppress UndefinedClass
 */
final class LlamaSessionTest extends TestCase
{
	private static string $server;
	private static string $model;
	private static ?string $apiKey;

	public static function setUpBeforeClass(): void
	{
		self::$server = getenv('LLAMA_SERVER') ?: '';
		self::$model  = getenv('MODEL_NAME') ?: 'local';
		self::$apiKey = getenv('API_KEY') ?: null;

		if (self::$server === '' || self::$model === '') {
			echo("LLAMA_SERVER must be set in environment.\n");
			self::markTestSkipped('LLAMA_SERVER must be set in environment.');
		}
	}

	public function testConnectionBasicProperties(): void
	{
		$conn = new Connection(self::$server, self::$apiKey, self::$model, 20);

		$this->assertSame(rtrim(self::$server, '/'), $conn->getEndpointUrl());
		$this->assertSame(self::$apiKey, $conn->getApiKey());
		$this->assertSame(self::$model, $conn->getModelName());
	}

	public function testQueryBulkReturnsResponse(): void
	{
		$conn = new Connection(self::$server, self::$apiKey, self::$model);
		$session = $conn->createSession("Du bist ein hilfsbereiter Assistent.");
		$response = $session->queryBulk("Was ist die Hauptstadt von Deutschland?");

		$this->assertIsString($response);
		$this->assertNotEmpty($response);
		$this->assertMatchesRegularExpression('/berlin/i', $response);
	}

	public function testHistoryContainsSystemPromptAndUserMessages(): void
	{
		$conn = new Connection(self::$server, self::$apiKey, self::$model);
		$session = $conn->createSession("System-Check");
		$session->queryBulk("Sag 'Hallo Welt'.");

		$history = $session->getHistory();

		$this->assertNotEmpty($history);
		$this->assertSame('system', $history[0]['role']);
		$this->assertSame('System-Check', $history[0]['content']);
	}

	public function testResetHistoryKeepsSystemPrompt(): void
	{
		$conn = new Connection(self::$server, self::$apiKey, self::$model);
		$session = $conn->createSession("Merke dir dies.");

		$session->queryBulk("Nenne eine Farbe.");
		$session->resetHistory();

		$history = $session->getHistory();

		$this->assertCount(1, $history);
		$this->assertSame('system', $history[0]['role']);
		$this->assertSame('Merke dir dies.', $history[0]['content']);
	}

	public function testStreamingQueryReturnsSomething(): void
	{
		$conn = new Connection(self::$server, self::$apiKey, self::$model);
		$session = $conn->createSession("Du bist ein hilfreicher Chatbot.");

		$stream = $session->queryStream("Was ist 2 + 2?");
		$this->assertInstanceOf(ResponseStream::class, $stream);

		$text = '';
		while (($delta = $stream->readDelta()) !== null) {
			$text .= $delta;
		}

		$stream->close();

		$this->assertNotEmpty($text);
		$this->assertStringContainsStringIgnoringCase("4", $text);
		$this->assertSame($text, $stream->getCollectedText());
	}

	public function testStreamingQueryWithPump(): void
	{
		$conn = new Connection(self::$server, self::$apiKey, self::$model);
		$session = $conn->createSession("Du bist ein hilfreicher Chatbot.");

		$stream = $session->queryStream("Was ist 2 + 2?");
		$this->assertInstanceOf(ResponseStream::class, $stream);

		$read = $stream->pump();
		$this->assertGreaterThan(0, $read);

		$text = $stream->getCollectedText();
		$this->assertStringContainsString('4', $text);
	}
}
