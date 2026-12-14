<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\Repository\TaxProfileRepository;
use MyInvoice\Tests\Support\FilingFixture;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The tax profile keeps the inputs of the 2027 credits (Act 180/2026 Sb.): months of study, preschool fees per
 * dependent child and the first year of sales records. Year 2099 keeps the test away from real profiles.
 */
#[Group('integration')]
final class TaxProfileCreditsTest extends TestCase
{
    private const YEAR = 2099;

    private ?FilingFixture $fx = null;
    private TaxProfileRepository $profiles;

    protected function setUp(): void
    {
        $this->fx = FilingFixture::boot($this);
        $this->profiles = $this->fx->container->get(TaxProfileRepository::class);
        $column = $this->fx->pdo->query("SHOW COLUMNS FROM tax_profiles LIKE 'childcare_expenses'")->fetch();
        if ($column === false) {
            self::markTestSkipped('Migrace 9019 (tax profile credits) není aplikovaná.');
        }
    }

    protected function tearDown(): void
    {
        if ($this->fx === null) {
            return;
        }
        $this->fx->pdo->prepare('DELETE FROM tax_profiles WHERE supplier_id = ? AND year = ?')
            ->execute([$this->fx->supplierId, self::YEAR]);
        $this->fx->restore();
    }

    public function testCreditInputsRoundTrip(): void
    {
        $saved = $this->profiles->upsert($this->fx->supplierId, self::YEAR, [
            'children_count' => 2,
            'student_months' => 15,
            // A third amount belongs to no dependent child and is dropped, a negative one counts as zero.
            'childcare_expenses' => [3600, -50, 9000],
            'sales_records_first_year' => true,
        ]);

        self::assertSame(12, $saved['student_months']);
        self::assertSame([3600.0, 0.0], $saved['childcare_expenses']);
        self::assertTrue($saved['sales_records_first_year']);

        // Fewer children later: the list follows the count; no fees leave the column empty.
        $saved = $this->profiles->upsert($this->fx->supplierId, self::YEAR, ['children_count' => 1, 'childcare_expenses' => [3600, 1200]]);
        self::assertSame([3600.0], $saved['childcare_expenses']);
        self::assertSame(0, $saved['student_months']);
        self::assertFalse($saved['sales_records_first_year']);

        $saved = $this->profiles->upsert($this->fx->supplierId, self::YEAR, ['children_count' => 0]);
        self::assertSame([], $saved['childcare_expenses']);
        $stmt = $this->fx->pdo->prepare('SELECT childcare_expenses FROM tax_profiles WHERE supplier_id = ? AND year = ?');
        $stmt->execute([$this->fx->supplierId, self::YEAR]);
        self::assertNull($stmt->fetchColumn());
    }
}
