<?php

namespace Pressmind\Tests\Unit\ORM\Object\MediaObject\DataType;

use Pressmind\DB\Adapter\AdapterInterface;
use Pressmind\ORM\Object\MediaObject\DataType\Table;
use Pressmind\Registry;
use Pressmind\Tests\Unit\AbstractTestCase;

class TableTest extends AbstractTestCase
{
    private function createTableRow(int $row, int $col, string $text, int $colspan = 1, string $style = '', int $width = 0, int $height = 0): \stdClass
    {
        $obj = new \stdClass();
        $obj->row = $row;
        $obj->col = $col;
        $obj->text = $text;
        $obj->colspan = $colspan;
        $obj->style = $style;
        $obj->width = $width;
        $obj->height = $height;
        return $obj;
    }

    /**
     * Creates a Table instance with a custom fetchAll result set injected via mock DB.
     */
    private function createTableWithDbRows(array $dbRows): Table
    {
        $adapter = $this->createMock(AdapterInterface::class);
        $adapter->method('fetchAll')->willReturn($dbRows);
        $adapter->method('fetchRow')->willReturn(null);
        $adapter->method('fetchOne')->willReturn(null);
        $adapter->method('getAffectedRows')->willReturn(0);
        $adapter->method('getTablePrefix')->willReturn('pmt2core_');
        $adapter->method('inTransaction')->willReturn(false);
        $adapter->method('execute')->willReturn(null);
        $adapter->method('insert')->willReturn(null);
        $adapter->method('replace')->willReturn(null);
        $adapter->method('update')->willReturn(null);
        $adapter->method('delete')->willReturn(null);
        $adapter->method('truncate')->willReturn(null);
        $adapter->method('batchInsert')->willReturn(1);
        $adapter->method('beginTransaction')->willReturn(null);
        $adapter->method('commit')->willReturn(null);
        $adapter->method('rollback')->willReturn(null);

        Registry::getInstance()->add('db', $adapter);

        $table = new Table();
        $table->id = 1;
        return $table;
    }

    public function testGetReturnsStructuredArrayFromDbResults(): void
    {
        $table = $this->createTableWithDbRows([
            $this->createTableRow(1, 1, 'Header A'),
            $this->createTableRow(1, 2, 'Header B'),
            $this->createTableRow(2, 1, 'Cell A'),
            $this->createTableRow(2, 2, 'Cell B'),
        ]);

        $result = $table->get();

        $this->assertIsArray($result);
        $this->assertCount(2, $result);
        $this->assertSame('Header A', $result[1][1]->text);
        $this->assertSame('Header B', $result[1][2]->text);
        $this->assertSame('Cell A', $result[2][1]->text);
        $this->assertSame('Cell B', $result[2][2]->text);
    }

    public function testGetReturnsEmptyArrayWhenNoData(): void
    {
        $table = new Table();
        $table->id = 99;

        $result = $table->get();

        $this->assertIsArray($result);
        $this->assertEmpty($result);
    }

    public function testAsHtmlReturnsNullWhenNoRows(): void
    {
        $table = new Table();
        $table->id = 99;

        $result = $table->asHTML();

        $this->assertNull($result);
    }

    public function testAsHtmlRendersTableWithTheadAndTbody(): void
    {
        $table = $this->createTableWithDbRows([
            $this->createTableRow(1, 1, 'Name'),
            $this->createTableRow(1, 2, 'Price'),
            $this->createTableRow(2, 1, 'Widget'),
            $this->createTableRow(2, 2, '9.99'),
        ]);

        $html = $table->asHTML('table table-hover', true);

        $this->assertStringContainsString('<table', $html);
        $this->assertStringContainsString('class="table table-hover"', $html);
        $this->assertStringContainsString('<thead>', $html);
        $this->assertStringContainsString('<th', $html);
        $this->assertStringContainsString('Name', $html);
        $this->assertStringContainsString('Price', $html);
        $this->assertStringContainsString('Widget', $html);
        $this->assertStringContainsString('9.99', $html);
        $this->assertStringContainsString('</tbody>', $html);
        $this->assertStringContainsString('</table>', $html);
    }

    public function testAsHtmlWithoutTheadRendersAllAsTbody(): void
    {
        $table = $this->createTableWithDbRows([
            $this->createTableRow(1, 1, 'A'),
            $this->createTableRow(2, 1, 'B'),
        ]);

        $html = $table->asHTML('', false);

        $this->assertStringNotContainsString('<thead>', $html);
        $this->assertStringContainsString('<tbody>', $html);
        $this->assertStringContainsString('A', $html);
        $this->assertStringContainsString('B', $html);
    }

    public function testAsHtmlRendersColspan(): void
    {
        $table = $this->createTableWithDbRows([
            $this->createTableRow(1, 1, 'Spanning', 3),
            $this->createTableRow(2, 1, 'X'),
        ]);

        $html = $table->asHTML('table', true);

        $this->assertStringContainsString('colspan="3"', $html);
    }

    public function testCellStylesAreOptInForHeadersAndBodyCells(): void
    {
        $table = $this->createTableWithDbRows([
            $this->createTableRow(1, 1, 'Prices', 1, 'header_1'),
            $this->createTableRow(2, 1, 'Option', 3, '12345678-9ABC-4DEF-8123-456789ABCDEF'),
            $this->createTableRow(3, 1, 'Details<br>per person'),
        ]);

        $this->assertSame(
            '<table class="table"/><thead><tr><th>Prices</th></tr></thead><tbody>'
            . '<tr><td colspan="3">Option</td></tr><tr><td>Details<br>per person</td></tr></tbody></table>',
            $table->asHTML('table', true)
        );

        $html = $table->asHTML('table', true, false, false, true);
        $this->assertStringContainsString('<table class="table"><thead>', $html);
        $this->assertStringContainsString('<th class="pm-table-field-header_1">Prices</th>', $html);
        $this->assertStringContainsString(
            '<td colspan="3" class="pm-table-field-12345678-9ABC-4DEF-8123-456789ABCDEF">Option</td>',
            $html
        );
        $this->assertStringContainsString('<td>Details<br>per person</td>', $html);
    }

    public function testCellStyleMapOnlyAppliesConfiguredClassesAndPreservesDimensions(): void
    {
        $table = $this->createTableWithDbRows([
            $this->createTableRow(1, 1, 'Total', 1, 'amount', 120, 25),
            $this->createTableRow(1, 2, '42', 1, 'other', 80, 25),
        ]);

        $html = $table->asHTML('', false, true, true, ['amount' => 'price text-end']);

        $this->assertStringContainsString('<table><tbody>', $html);
        $this->assertStringContainsString('<td class="price text-end" style="width:120px;height:25px">Total</td>', $html);
        $this->assertStringContainsString('<td style="width:80px;height:25px">42</td>', $html);
    }

    public function testAutomaticClassesIgnoreMissingAndUnsafeStyleIds(): void
    {
        $unstyled = $this->createTableRow(1, 1, 'Plain');
        $unstyled->style = null;
        $table = $this->createTableWithDbRows([
            $unstyled,
            $this->createTableRow(1, 2, 'Invalid', 1, 'name" title="other'),
            $this->createTableRow(1, 3, 'Spaces', 1, 'one two'),
            $this->createTableRow(1, 4, 'Numeric', 1, '42'),
        ]);

        $html = $table->asHTML('', false, false, false, true);

        $this->assertStringContainsString('<td>Plain</td><td>Invalid</td><td>Spaces</td>', $html);
        $this->assertStringContainsString('<td class="pm-table-field-42">Numeric</td>', $html);
    }

    public function testMappedClassesAreEscapedAsOneHtmlAttribute(): void
    {
        $table = $this->createTableWithDbRows([$this->createTableRow(1, 1, 'Price', 1, 'price')]);

        $html = $table->asHTML('', false, false, false, ['price' => 'a&b" title="x']);

        $this->assertStringContainsString('<td class="a&amp;b&quot; title=&quot;x">Price</td>', $html);
    }
}
