<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Timeline;

use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\TaxConstantsRepository;
use MyInvoice\Repository\TaxProfileRepository;
use MyInvoice\Service\Timeline\InsuranceAdvanceAmounts;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The minimum monthly advances that come out of the code defaults (no `tax_constants` override), on an in-memory
 * SQLite database.
 */
final class InsuranceAdvanceAmountsTest extends TestCase
{
    private PDO $pdo;
    private InsuranceAdvanceAmounts $amounts;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('CREATE TABLE tax_constants (year INTEGER PRIMARY KEY, data TEXT NOT NULL)');
        $this->pdo->exec('CREATE TABLE tax_profiles (id INTEGER PRIMARY KEY, supplier_id INTEGER, year INTEGER, activity_rate INTEGER, use_actual_expenses INTEGER, actual_expenses REAL, flat_tax_band TEXT, is_secondary INTEGER, spouse_credit INTEGER, children_count INTEGER, student_months INTEGER, childcare_expenses TEXT, sales_records_first_year INTEGER, mortgage_interest REAL, pension_contrib REAL, life_insurance REAL, donations REAL)');

        $conn = new Connection($this->createStub(Config::class));
        (new \ReflectionClass($conn))->getProperty('pdo')->setValue($conn, $this->pdo);
        $this->amounts = new InsuranceAdvanceAmounts(new TaxConstantsRepository($conn), new TaxProfileRepository($conn));
    }

    /** @return iterable<string, array{int, bool, float, float}> year, secondary activity, social, health */
    public static function minimums(): iterable
    {
        yield '2026, main activity' => [2026, false, 5005.0, 3306.0];
        yield '2027, main activity' => [2027, false, 5281.0, 3488.0];
        yield '2027, secondary activity' => [2027, true, 1660.0, 3488.0];
    }

    #[DataProvider('minimums')]
    public function testMinimumAdvances(int $year, bool $secondary, float $social, float $health): void
    {
        if ($secondary) {
            $this->pdo->exec("INSERT INTO tax_profiles (supplier_id, year, is_secondary) VALUES (1, $year, 1)");
        }

        self::assertSame(
            ['social' => $social, 'health' => $health, 'secondary' => $secondary, 'constants_year' => $year],
            $this->amounts->minimum(1, $year),
        );
    }
}
