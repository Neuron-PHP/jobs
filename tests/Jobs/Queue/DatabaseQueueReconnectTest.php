<?php

namespace Tests\Jobs\Queue;

use Neuron\Jobs\IJob;
use Neuron\Jobs\Queue\DatabaseQueue;
use PHPUnit\Framework\TestCase;

class ReconnectTestJob implements IJob
{
	public function getName(): string
	{
		return 'ReconnectTestJob';
	}

	public function run( array $argv = [] ): mixed
	{
		return true;
	}
}

/**
 * A connection whose server has gone: every statement fails the way pdo_pgsql
 * reports a socket the database closed.
 */
class LostPdo extends \PDO
{
	public function __construct( private string $failure = 'SQLSTATE[HY000]: General error: 7 no connection to the server' )
	{
		parent::__construct( 'sqlite::memory:' );
	}

	public function prepare( string $query, array $options = [] ): \PDOStatement|false
	{
		throw new \PDOException( $this->failure );
	}

	public function query( string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs ): \PDOStatement|false
	{
		throw new \PDOException( $this->failure );
	}
}

/**
 * Hands out the connections it is given, in order, and counts how many were
 * asked for.
 */
class ScriptedConnectionQueue extends DatabaseQueue
{
	/** @var \PDO[] */
	public static array $connections = [];
	public static int $opened = 0;

	protected function connect( array $config ): \PDO
	{
		self::$opened++;

		return array_shift( self::$connections ) ?? throw new \RuntimeException( 'No connection scripted' );
	}
}

/**
 * A long-lived process keeps one queue connection for days; when the database
 * restarts, that connection is dead. The queue reopens one it opened itself and
 * retries the operation once.
 */
class DatabaseQueueReconnectTest extends TestCase
{
	private string $path;

	protected function setUp(): void
	{
		parent::setUp();

		$this->path = tempnam( sys_get_temp_dir(), 'queue' );

		$pdo = $this->open();
		$pdo->exec( 'CREATE TABLE jobs ( id TEXT PRIMARY KEY, queue TEXT NOT NULL, payload TEXT NOT NULL,
			attempts INTEGER DEFAULT 0, reserved_at INTEGER NULL, available_at INTEGER NOT NULL, created_at INTEGER NOT NULL )' );
		$pdo->exec( 'CREATE TABLE failed_jobs ( id TEXT PRIMARY KEY, queue TEXT NOT NULL, payload TEXT NOT NULL,
			exception TEXT NOT NULL, failed_at INTEGER NOT NULL )' );

		ScriptedConnectionQueue::$connections = [];
		ScriptedConnectionQueue::$opened = 0;
	}

	protected function tearDown(): void
	{
		@unlink( $this->path );

		parent::tearDown();
	}

	private function open(): \PDO
	{
		$pdo = new \PDO( 'sqlite:' . $this->path );
		$pdo->setAttribute( \PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION );
		$pdo->setAttribute( \PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC );

		return $pdo;
	}

	private function queueWith( \PDO ...$connections ): ScriptedConnectionQueue
	{
		ScriptedConnectionQueue::$connections = $connections;

		return new ScriptedConnectionQueue( [ 'adapter' => 'sqlite', 'name' => $this->path ] );
	}

	public function testPushReconnectsWhenTheConnectionWasLost(): void
	{
		$queue = $this->queueWith( new LostPdo(), $this->open() );

		$id = $queue->push( new ReconnectTestJob(), [], 'monitors' );

		$this->assertSame( 2, ScriptedConnectionQueue::$opened );
		$this->assertSame( 1, $queue->size( 'monitors' ) );
		$this->assertNotNull( $queue->findJob( $id ) );
	}

	public function testPopReconnectsWhenTheConnectionWasLost(): void
	{
		$this->queueWith( $this->open() )->push( new ReconnectTestJob(), [], 'monitors' );

		$queue = $this->queueWith( new LostPdo(), $this->open() );

		$this->assertNotNull( $queue->pop( 'monitors' ) );
	}

	public function testAnAdminShutdownIsALostConnection(): void
	{
		$queue = $this->queueWith(
			new LostPdo( 'SQLSTATE[HY000]: General error: 7 FATAL:  terminating connection due to administrator command' ),
			$this->open()
		);

		$queue->push( new ReconnectTestJob(), [], 'monitors' );

		$this->assertSame( 1, $queue->size( 'monitors' ) );
	}

	public function testTheConnectionStaysReplacedAfterReconnecting(): void
	{
		$queue = $this->queueWith( new LostPdo(), $this->open() );

		$queue->push( new ReconnectTestJob(), [], 'monitors' );
		$queue->push( new ReconnectTestJob(), [], 'monitors' );

		$this->assertSame( 2, ScriptedConnectionQueue::$opened );
		$this->assertSame( 2, $queue->size( 'monitors' ) );
	}

	public function testAnotherDatabaseErrorIsNotRetried(): void
	{
		$queue = $this->queueWith( new LostPdo( 'SQLSTATE[23000]: Integrity constraint violation' ), $this->open() );

		try
		{
			$queue->push( new ReconnectTestJob(), [], 'monitors' );
			$this->fail( 'Expected the error to be thrown' );
		}
		catch( \PDOException $e )
		{
			$this->assertStringContainsString( 'Integrity constraint', $e->getMessage() );
		}

		$this->assertSame( 1, ScriptedConnectionQueue::$opened );
	}

	public function testItRetriesOnlyOnce(): void
	{
		$queue = $this->queueWith( new LostPdo(), new LostPdo(), $this->open() );

		try
		{
			$queue->push( new ReconnectTestJob(), [], 'monitors' );
			$this->fail( 'Expected the error to be thrown' );
		}
		catch( \PDOException $e )
		{
			$this->assertStringContainsString( 'no connection to the server', $e->getMessage() );
		}

		$this->assertSame( 2, ScriptedConnectionQueue::$opened );
	}

	public function testAnOperationThatCallsAnotherReconnectsOnce(): void
	{
		$this->queueWith( $this->open() )->push( new ReconnectTestJob(), [], 'monitors' );
		$job = $this->queueWith( $this->open() )->pop( 'monitors' );

		// failed() calls delete(); the lost connection is reopened once, by failed().
		ScriptedConnectionQueue::$opened = 0;
		$queue = $this->queueWith( new LostPdo(), $this->open() );
		$queue->failed( $job, new \RuntimeException( 'boom' ) );

		$this->assertSame( 2, ScriptedConnectionQueue::$opened );
		$this->assertSame( 1, $queue->countFailedJobs() );
		$this->assertNull( $queue->findJob( $job->getId() ) );
	}

	public function testAConnectionHandedInIsNotReplaced(): void
	{
		$queue = new ScriptedConnectionQueue( [ 'adapter' => 'sqlite', 'name' => $this->path ], new LostPdo() );

		$this->expectException( \PDOException::class );

		try
		{
			$queue->push( new ReconnectTestJob(), [], 'monitors' );
		}
		finally
		{
			$this->assertSame( 0, ScriptedConnectionQueue::$opened );
		}
	}
}
