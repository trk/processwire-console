<?php // __(file-not-translatable)

declare(strict_types=1);

namespace Totoglu\Console\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use ProcessWire\ProcessWire;
use ProcessWire\WireDatabasePDO;
use RuntimeException;
use Totoglu\Console\Migration\Migrator;
use Totoglu\Console\Queue\QueueManager;

final class SqliteQueryLog
{
	/** @var list<string> */
	public array $queries = [];
}

final class QueueAndMigratorMultiDbTest extends TestCase
{
	private string $tempSiteDir;

	protected function setUp(): void
	{
		parent::setUp();
		$this->ensureStandaloneProcessWireStubs();
		$this->tempSiteDir = sys_get_temp_dir() . '/pw_console_multidb_' . bin2hex(random_bytes(4));
		mkdir($this->tempSiteDir . '/migrations', 0755, true);
		mkdir($this->tempSiteDir . '/modules', 0755, true);
	}

	protected function tearDown(): void
	{
		$this->removeDirectory($this->tempSiteDir);
		parent::tearDown();
	}

	public function testQueueManagerAcceptsProcessWireInstanceAndExecutesFullLifecycleOnSqlite(): void
	{
		if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
			$this->markTestSkipped('pdo_sqlite extension is required.');
		}

		[$wire, $recordedSql] = $this->createSqliteProcessWireHarness('sqlite');

		// Passing ProcessWire directly must NOT throw TypeError
		$manager = new QueueManager($wire);
		$manager->ensureTables();

		$jobId1 = $manager->push('SendWelcomeEmailQueue', ['user_id' => 42], 'emails', 0);
		$jobId2 = $manager->push('SyncCatalogQueue', ['sku' => 'ABC-1'], 'emails', 0);
		$this->assertGreaterThan(0, $jobId1);
		$this->assertGreaterThan($jobId1, $jobId2);

		// Pop first job on SQLite (must succeed without FOR UPDATE syntax error)
		$popped1 = $manager->pop('emails');
		$this->assertIsArray($popped1);
		$this->assertSame($jobId1, (int) $popped1['id']);
		$this->assertSame(1, (int) $popped1['attempts']);

		// Release first job and pop again
		$manager->releaseJob($jobId1, 0);
		$rePopped1 = $manager->pop('emails');
		$this->assertIsArray($rePopped1);
		$this->assertSame(2, (int) $rePopped1['attempts']);

		// Mark both jobs failed and test retryJob + retryAllFailed + clearFailedJobs on SQLite
		$manager->markFailed($rePopped1, new RuntimeException('SMTP timeout'));
		$popped2 = $manager->pop('emails');
		$this->assertIsArray($popped2);
		$manager->markFailed($popped2, new RuntimeException('Catalog API 503'));

		$this->assertSame(2, $manager->countFailedJobs());
		$failedList = $manager->getFailedJobs(10);
		$this->assertCount(2, $failedList);

		$firstFailedId = (int) $failedList[1]['id'];
		$singleFailed = $manager->getFailedJob($firstFailedId);
		$this->assertIsArray($singleFailed);
		$this->assertStringContainsString('SMTP timeout', (string) $singleFailed['exception']);

		$this->assertTrue($manager->retryJob($firstFailedId));
		$this->assertSame(1, $manager->countFailedJobs());

		$retriedCount = $manager->retryAllFailed();
		$this->assertSame(1, $retriedCount);
		$this->assertSame(0, $manager->countFailedJobs());

		// Pop both retried jobs, fail one, and verify clearFailedJobs skips MySQL ALTER TABLE on SQLite
		$retriedJobA = $manager->pop('emails');
		$retriedJobB = $manager->pop('emails');
		$this->assertIsArray($retriedJobA);
		$this->assertIsArray($retriedJobB);
		$manager->deleteJob((int) $retriedJobA['id']);
		$manager->markFailed($retriedJobB, new RuntimeException('Permanent failure'));

		$this->assertSame(1, $manager->clearFailedJobs());
		$this->assertSame(0, $manager->countFailedJobs());
		$this->assertNull($manager->pop('emails'));

		foreach ($recordedSql->queries as $sql) {
			$this->assertStringNotContainsStringIgnoringCase('FOR UPDATE', $sql, 'SQLite queries must never include FOR UPDATE.');
			$this->assertStringNotContainsStringIgnoringCase('AUTO_INCREMENT = 1', $sql, 'SQLite clearFailedJobs must not emit MySQL ALTER TABLE AUTO_INCREMENT.');
		}
	}

	public function testQueueManagerRetainsRowLockingForMysqlAndPostgresDialects(): void
	{
		if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
			$this->markTestSkipped('pdo_sqlite extension is required.');
		}

		foreach (['mysql', 'pgsql'] as $lockingDialect) {
			[$wire, $recordedSql] = $this->createSqliteProcessWireHarness($lockingDialect, true);
			$manager = new QueueManager($wire->database);
			$manager->ensureTables();
			$jobId = $manager->push('TestQueue', ['ok' => true]);
			$job = $manager->pop();
			$this->assertIsArray($job);
			$this->assertSame($jobId, (int) $job['id']);

			$manager->markFailed($job, new RuntimeException('Boom'));
			$failed = $manager->getFailedJobs();
			$this->assertTrue($manager->retryJob((int) $failed[0]['id']));

			$forUpdateQueries = array_values(array_filter(
				$recordedSql->queries,
				static fn(string $q): bool => stripos($q, 'FOR UPDATE') !== false
			));
			$this->assertNotEmpty($forUpdateQueries, "Expected FOR UPDATE locking queries for dialect '{$lockingDialect}'.");
		}
	}

	public function testMigratorAcceptsProcessWireInstanceAndRunsLifecycleOnSqlite(): void
	{
		if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
			$this->markTestSkipped('pdo_sqlite extension is required.');
		}

		$migrationFile = $this->tempSiteDir . '/migrations/2026_12_12_000001_create_demo_marker.php';
		$markerFile = $this->tempSiteDir . '/migrated.flag';
		file_put_contents(
			$migrationFile,
			"<?php\ndeclare(strict_types=1);\nreturn new class {\n\tpublic function up(): void { file_put_contents(" . var_export($markerFile, true) . ", 'up'); }\n\tpublic function down(): void { @unlink(" . var_export($markerFile, true) . "); }\n};\n"
		);

		[$wire] = $this->createSqliteProcessWireHarness('sqlite');
		$migrator = new Migrator($wire);

		$this->assertTrue($migrator->install());
		$this->assertFalse($migrator->install());
		$this->assertSame(['2026_12_12_000001_create_demo_marker.php'], $migrator->getPending());

		$runResult = $migrator->runPending();
		$this->assertSame(['2026_12_12_000001_create_demo_marker.php'], $runResult['applied']);
		$this->assertSame([], $runResult['errors']);
		$this->assertFileExists($markerFile);
		$this->assertSame([], $migrator->getPending());

		$rollbackResult = $migrator->rollbackLastBatch();
		$this->assertSame(['2026_12_12_000001_create_demo_marker.php'], $rollbackResult['rolledBack']);
		$this->assertFileDoesNotExist($markerFile);
	}

	private function ensureStandaloneProcessWireStubs(): void
	{
		if (!class_exists(WireDatabasePDO::class)) {
			eval('
				namespace ProcessWire;

				class WireDatabasePDO
				{
					protected \PDO $pdo;
					protected string $dialectLabel;
					protected object $log;
					protected bool $stripLock;

					public function __construct(\PDO $pdo, string $dialectLabel, object $log, bool $stripLock = false)
					{
						$this->pdo = $pdo;
						$this->dialectLabel = $dialectLabel;
						$this->log = $log;
						$this->stripLock = $stripLock;
					}

					public function dialect(): object
					{
						$label = $this->dialectLabel;
						return new class($label) {
							public function __construct(private string $n) {}
							public function name(): string { return $this->n; }
						};
					}

					public function escapeTable($table): string
					{
						return (string) preg_replace("/[^A-Za-z0-9_]/", "", (string) $table);
					}

					public function exec($statement, $note = "")
					{
						$sql = (string) $statement;
						$this->log->queries[] = $sql;
						if ($this->stripLock && stripos($sql, "AUTO_INCREMENT = 1") !== false) {
							return 0;
						}
						$total = 0;
						foreach (self::translateDdl($sql) as $part) {
							$res = $this->pdo->exec($part);
							if ($res !== false) {
								$total += $res;
							}
						}
						return $total;
					}

					public function prepare($statement, $driver_options = [], $note = "")
					{
						$sql = (string) $statement;
						$this->log->queries[] = $sql;
						$clean = $this->stripLock ? (string) preg_replace("/\s+FOR\s+UPDATE\b/i", "", $sql) : $sql;
						return $this->pdo->prepare($clean, is_array($driver_options) ? $driver_options : []);
					}

					public function query($statement, $note = "")
					{
						$sql = (string) $statement;
						$this->log->queries[] = $sql;
						$clean = $this->stripLock ? (string) preg_replace("/\s+FOR\s+UPDATE\b/i", "", $sql) : $sql;
						return $this->pdo->query($clean);
					}

					public function beginTransaction(): bool { return $this->pdo->beginTransaction(); }
					public function commit(): bool { return $this->pdo->commit(); }
					public function rollBack(): bool { return $this->pdo->rollBack(); }
					public function inTransaction(): bool { return $this->pdo->inTransaction(); }
					public function lastInsertId($name = null): string { return (string) $this->pdo->lastInsertId($name); }
					public function getAttribute($attribute): mixed { return $this->pdo->getAttribute((int) $attribute); }

					/** @return list<string> */
					public static function translateDdl(string $sql): array
					{
						if (stripos($sql, "CREATE TABLE") === false) {
							return [$sql];
						}
						$extraIndexes = [];
						if (preg_match("/CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\s+`?([A-Za-z0-9_]+)`?/i", $sql, $tm) === 1) {
							$tbl = $tm[1];
							if (preg_match_all("/,\s*INDEX\s+([A-Za-z0-9_]+)\s*\(([^)]+)\)/i", $sql, $im, PREG_SET_ORDER)) {
								foreach ($im as $hit) {
									$extraIndexes[] = "CREATE INDEX IF NOT EXISTS `{$tbl}__{$hit[1]}` ON `{$tbl}` ({$hit[2]})";
									$sql = str_replace($hit[0], "", $sql);
								}
							}
						}
						$sql = (string) preg_replace("/,\s*PRIMARY\s+KEY\s*\(\s*`?id`?\s*\)/i", "", $sql);
						$sql = (string) preg_replace("/(`?id`?)\s+INT\s+UNSIGNED(?:\s+NOT\s+NULL)?\s+AUTO_INCREMENT(?:\s+PRIMARY\s+KEY)?/i", "$1 INTEGER PRIMARY KEY AUTOINCREMENT", $sql);
						$sql = (string) preg_replace("/\bINT\s+UNSIGNED\b/i", "INTEGER", $sql);
						$sql = (string) preg_replace("/\bLONGTEXT\b/i", "TEXT", $sql);
						$sql = (string) preg_replace("/\)\s*ENGINE\s*=\s*[A-Za-z0-9_]+[^;]*/i", ")", $sql);

						return array_merge([trim($sql)], $extraIndexes);
					}
				}
			');
		}

		if (!class_exists(ProcessWire::class)) {
			eval('
				namespace ProcessWire;

				class ProcessWire
				{
					public WireDatabasePDO $database;
					public object $config;
					public object $modules;
					public object $files;

					public static function getCurrentInstance(): ?self
					{
						return null;
					}

					public function __construct(WireDatabasePDO $database, string $siteRoot)
					{
						$this->database = $database;
						$root = rtrim($siteRoot, "/") . "/";
						$this->config = (object) [
							"paths" => (object) [
								"site" => $root,
								"siteModules" => $root . "modules/",
							],
						];
						$this->modules = new class {
							public function isInstalled(string $name): bool { return false; }
						};
						$this->files = new class {
							public function mkdir(string $path, bool $recursive = false): bool
							{
								return is_dir($path) || @mkdir($path, 0755, $recursive);
							}
						};
					}
				}
			');
		}
	}

	/**
	 * @return array{0: ProcessWire, 1: SqliteQueryLog}
	 */
	private function createSqliteProcessWireHarness(string $reportedDialect, bool $stripForUpdateBeforeSqliteExec = false): array
	{
		$recorder = new SqliteQueryLog();
		$pdo = new PDO('sqlite::memory:');
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

		$dbRef = new \ReflectionClass(WireDatabasePDO::class);
		if (!$dbRef->hasMethod('pdoReader')) {
			/** @var WireDatabasePDO $db */
			$db = $dbRef->newInstance($pdo, $reportedDialect, $recorder, $stripForUpdateBeforeSqliteExec);
			/** @var ProcessWire $wire */
			$wire = (new \ReflectionClass(ProcessWire::class))->newInstance($db, $this->tempSiteDir);

			return [$wire, $recorder];
		}

		if (!class_exists('_PwConsoleRealCoreSqliteAdapter', false)) {
			eval('
				class _PwConsoleRealCoreSqliteAdapter extends \ProcessWire\WireDatabasePDO
				{
					public function __construct(
						private \PDO $sqlitePdo,
						private string $dialectLabel,
						private \Totoglu\Console\Tests\Unit\SqliteQueryLog $rec,
						private bool $stripLock
					) {
					}

					public function dialect()
					{
						$label = $this->dialectLabel;
						return new class($label) {
							public function __construct(private string $n) {}
							public function name(): string { return $this->n; }
						};
					}

					public function escapeTable($table)
					{
						return (string) preg_replace("/[^A-Za-z0-9_]/", "", (string) $table);
					}

					public function exec($statement, $note = "")
					{
						$sql = is_string($statement) ? $statement : "";
						$this->rec->queries[] = $sql;
						if ($this->stripLock && stripos($sql, "AUTO_INCREMENT = 1") !== false) {
							return 0;
						}
						$total = 0;
						foreach (self::translateDdl($sql) as $part) {
							$res = $this->sqlitePdo->exec($part);
							if ($res !== false) {
								$total += $res;
							}
						}
						return $total;
					}

					/** @return list<string> */
					private static function translateDdl(string $sql): array
					{
						if (stripos($sql, "CREATE TABLE") === false) {
							return [$sql];
						}
						$extraIndexes = [];
						if (preg_match("/CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\s+`?([A-Za-z0-9_]+)`?/i", $sql, $tm) === 1) {
							$tbl = $tm[1];
							if (preg_match_all("/,\s*INDEX\s+([A-Za-z0-9_]+)\s*\(([^)]+)\)/i", $sql, $im, PREG_SET_ORDER)) {
								foreach ($im as $hit) {
									$extraIndexes[] = "CREATE INDEX IF NOT EXISTS `{$tbl}__{$hit[1]}` ON `{$tbl}` ({$hit[2]})";
									$sql = str_replace($hit[0], "", $sql);
								}
							}
						}
						$sql = (string) preg_replace("/,\s*PRIMARY\s+KEY\s*\(\s*`?id`?\s*\)/i", "", $sql);
						$sql = (string) preg_replace("/(`?id`?)\s+INT\s+UNSIGNED(?:\s+NOT\s+NULL)?\s+AUTO_INCREMENT(?:\s+PRIMARY\s+KEY)?/i", "$1 INTEGER PRIMARY KEY AUTOINCREMENT", $sql);
						$sql = (string) preg_replace("/\bINT\s+UNSIGNED\b/i", "INTEGER", $sql);
						$sql = (string) preg_replace("/\bLONGTEXT\b/i", "TEXT", $sql);
						$sql = (string) preg_replace("/\)\s*ENGINE\s*=\s*[A-Za-z0-9_]+[^;]*/i", ")", $sql);

						return array_merge([trim($sql)], $extraIndexes);
					}

					public function prepare($statement, $driver_options = [], $note = "")
					{
						$sql = (string) $statement;
						$this->rec->queries[] = $sql;
						$clean = $this->stripLock ? (string) preg_replace("/\s+FOR\s+UPDATE\b/i", "", $sql) : $sql;
						return $this->sqlitePdo->prepare($clean, is_array($driver_options) ? $driver_options : []);
					}

					public function query($statement, $note = "")
					{
						$sql = (string) $statement;
						$this->rec->queries[] = $sql;
						$clean = $this->stripLock ? (string) preg_replace("/\s+FOR\s+UPDATE\b/i", "", $sql) : $sql;
						return $this->sqlitePdo->query($clean);
					}

					public function beginTransaction() { return $this->sqlitePdo->beginTransaction(); }
					public function commit() { return $this->sqlitePdo->commit(); }
					public function rollBack() { return $this->sqlitePdo->rollBack(); }
					public function inTransaction() { return $this->sqlitePdo->inTransaction(); }
					public function lastInsertId($name = null) { return (string) $this->sqlitePdo->lastInsertId($name); }
					public function getAttribute($attribute) { return $this->sqlitePdo->getAttribute((int) $attribute); }
				}
			');
		}

		/** @var class-string $adapterClass */
		$adapterClass = implode('', ['_PwConsoleRealCore', 'SqliteAdapter']);
		/** @var WireDatabasePDO $db */
		$db = (new \ReflectionClass($adapterClass))->newInstance($pdo, $reportedDialect, $recorder, $stripForUpdateBeforeSqliteExec);

		if (!class_exists('_PwConsoleRealCoreProcessWireStub', false)) {
			eval('
				class _PwConsoleRealCoreProcessWireStub extends \ProcessWire\ProcessWire
				{
					/** @var array<string, mixed> */
					private array $localVars = [];

					/** @param array<string, mixed> $vars */
					public function __construct(array $vars)
					{
						$this->localVars = $vars;
					}

					public function __get($name)
					{
						return $this->localVars[(string) $name] ?? null;
					}

					public function __destruct()
					{
					}
				}
			');
		}

		$siteDir = rtrim($this->tempSiteDir, '/') . '/';
		/** @var class-string $pwStubClass */
		$pwStubClass = implode('', ['_PwConsoleRealCore', 'ProcessWireStub']);
		/** @var ProcessWire $wire */
		$wire = (new \ReflectionClass($pwStubClass))->newInstance([
			'database' => $db,
			'config' => (object) [
				'paths' => (object) [
					'site' => $siteDir,
					'siteModules' => $siteDir . 'modules/',
				],
			],
			'modules' => new class {
				public function isInstalled(string $name): bool
				{
					return false;
				}
			},
			'files' => new class {
				public function mkdir(string $path, bool $recursive = false): bool
				{
					return is_dir($path) || @mkdir($path, 0755, $recursive);
				}
			},
		]);

		return [$wire, $recorder];
	}

	private function removeDirectory(string $dir): void
	{
		if (!is_dir($dir)) {
			return;
		}
		foreach (scandir($dir) ?: [] as $item) {
			if ($item === '.' || $item === '..') {
				continue;
			}
			$path = $dir . '/' . $item;
			if (is_dir($path)) {
				$this->removeDirectory($path);
			} else {
				@unlink($path);
			}
		}
		@rmdir($dir);
	}
}
