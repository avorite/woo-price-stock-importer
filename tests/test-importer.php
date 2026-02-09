<?php
/**
 * Простой пример теста для импортера.
 * Этот тест демонстрационный и требует запущенного WP тестового окружения.
 */
class WPI_Importer_Test extends WP_UnitTestCase {
    public function test_extract_items_from_xml() {
        $xml = "<root><product><sku>TEST-SKU</sku><price>12.50</price><stock>5</stock></product></root>";
        $sxml = simplexml_load_string( $xml );
        $items = WPI_Importer::extract_items_from_xml( $sxml );
        $this->assertNotEmpty( $items );
        $this->assertEquals( 'TEST-SKU', $items[0]['sku'] );
        $this->assertEquals( '12.50', $items[0]['price'] );
        $this->assertEquals( '5', $items[0]['stock'] );
    }
}
<?php
/**
 * Простой пример теста для импортера.
 * Этот тест демонстрационный и требует запущенного WP тестового окружения.
 */
class WPI_Importer_Test extends WP_UnitTestCase {
    public function test_extract_items_from_xml() {
        $xml = "<root><product><sku>TEST-SKU</sku><price>12.50</price><stock>5</stock></product></root>";
        $sxml = simplexml_load_string( $xml );
        $items = WPI_Importer::extract_items_from_xml( $sxml );
        $this->assertNotEmpty( $items );
        $this->assertEquals( 'TEST-SKU', $items[0]['sku'] );
        $this->assertEquals( '12.50', $items[0]['price'] );
        $this->assertEquals( '5', $items[0]['stock'] );
    }
}
