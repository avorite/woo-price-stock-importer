<?php
/**
 * Standalone XML parsing test script
 * Tests the extract_items_from_xml logic against real price.xml file
 */

// Standalone function based on WPI_Importer::extract_items_from_xml
function extract_items_from_xml($xml) {
    $items = array();

    // Determine candidate product nodes: prefer <offer>, <product>, <item>
    $candidates = array();
    if ($xml->xpath('//ns:offer')) {
        $candidates = $xml->xpath('//ns:offer');
    } elseif ($xml->xpath('//offer')) {
        $candidates = $xml->xpath('//offer');
    } elseif ($xml->xpath('//ns:product')) {
        $candidates = $xml->xpath('//ns:product');
    } elseif ($xml->xpath('//product')) {
        $candidates = $xml->xpath('//product');
    } elseif ($xml->xpath('//ns:item')) {
        $candidates = $xml->xpath('//ns:item');
    } elseif ($xml->xpath('//item')) {
        $candidates = $xml->xpath('//item');
    } else {
        foreach ($xml->children() as $child) {
            $candidates[] = $child;
        }
    }

    foreach ($candidates as $node) {
        $sku = null;

        // 1) Some feeds put SKU in <param name="Артикул">VALUE</param>
        if (isset($node->param)) {
            foreach ($node->param as $param) {
                $attr = '';
                if (isset($param['name'])) {
                    $attr = (string)$param['name'];
                }
                $val = trim((string)$param);
                if ($val === '') {
                    continue;
                }
                if (mb_stripos($attr, 'артик') !== false || mb_stripos($attr, 'sku') !== false || mb_stripos($attr, 'article') !== false || mb_stripos($attr, 'арт') !== false) {
                    $sku = $val;
                    break;
                }
            }
        }

        // 2) Direct <sku> child
        if (!$sku) {
            $sku = find_child_value_by_key($node, 'sku');
        }
        if (!$sku) {
            $sku = find_in_children($node, 'sku');
        }

        // if still no SKU, try param-like children deeper
        if (!$sku) {
            foreach ($node->children() as $ch) {
                foreach ($ch->children() as $sub) {
                    if (strtolower((string)$sub->getName()) === 'param' && isset($sub['name'])) {
                        $attr = (string)$sub['name'];
                        $val = trim((string)$sub);
                        if ($val !== '' && (mb_stripos($attr, 'артик') !== false || mb_stripos($attr, 'sku') !== false)) {
                            $sku = $val;
                            break 2;
                        }
                    }
                }
            }
        }

        if (!$sku) {
            continue;
        }

        // Price: prefer <price>
        $price = null;
        if (isset($node->price)) {
            $price = trim((string)$node->price);
        } else {
            $price = find_child_value_by_key($node, 'price');
            if (!$price) {
                $price = find_in_children($node, 'price');
            }
        }

        // Stock: prefer <stock_quantity> or <stock> or <quantity>
        $stock = null;
        if (isset($node->stock_quantity)) {
            $stock = trim((string)$node->stock_quantity);
        } elseif (isset($node->stock)) {
            $stock = trim((string)$node->stock);
        } else {
            $stock = find_child_value_by_key($node, 'stock');
            if (!$stock) {
                $stock = find_child_value_by_key($node, 'quantity');
            }
            if (!$stock) {
                $stock = find_in_children($node, 'stock');
            }
        }

        // Regular (old) price: <price_old>
        $price_old = null;
        if (isset($node->price_old)) {
            $price_old = trim((string)$node->price_old);
        } else {
            $price_old = find_child_value_by_key($node, 'price_old');
        }

        // Available attribute on the <offer> node
        $available = null;
        if (isset($node['available'])) {
            $available = strtolower(trim((string)$node['available'])) === 'true';
        }

        $items[] = array(
            'sku' => trim((string)$sku),
            'price' => $price !== null ? trim((string)$price) : null,
            'price_old' => $price_old !== null ? trim((string)$price_old) : null,
            'stock_quantity' => $stock !== null ? trim((string)$stock) : null,
            'available' => $available,
        );
    }

    return $items;
}

function find_child_value_by_key($node, $key) {
    foreach ($node->children() as $ch) {
        $name = strtolower((string)$ch->getName());
        if (strpos($name, $key) !== false) {
            return (string)$ch;
        }
    }
    return null;
}

function find_in_children($node, $key) {
    foreach ($node->children() as $ch) {
        $val = find_child_value_by_key($ch, $key);
        if ($val) {
            return $val;
        }
    }
    return null;
}

// Main execution
echo "=== XML Parsing Test ===\n\n";

// Load XML file
// Update this path to point to your test XML file
$xml_file = '/path/to/your/test/price.xml';

if (!file_exists($xml_file)) {
    die("Error: XML file not found at {$xml_file}\n");
}

$content = file_get_contents($xml_file);
if ($content === false) {
    die("Error: Cannot read XML file\n");
}

// Parse XML safely
libxml_use_internal_errors(true);
if (function_exists('libxml_disable_entity_loader')) {
    @libxml_disable_entity_loader(true);
}

$xml = simplexml_load_string($content);
if ($xml === false) {
    die("Error: XML parsing failed\n");
}

// Register namespace if needed (update with your actual namespace)
// $xml->registerXPathNamespace('ns', 'http://your-domain.com');

// Extract items
$items = extract_items_from_xml($xml);

// Calculate statistics
$total_offers = count($items);
$missing_sku = 0;
$has_price_old = 0;
$zero_stock = 0;
$not_available = 0;

foreach ($items as $item) {
    if (empty($item['sku'])) {
        $missing_sku++;
    }
    if (!empty($item['price_old'])) {
        $has_price_old++;
    }
    if ($item['stock_quantity'] === '0' || $item['stock_quantity'] === 0) {
        $zero_stock++;
    }
    if ($item['available'] === false) {
        $not_available++;
    }
}

// Print results
echo "Total offers found: {$total_offers}\n\n";

echo "First 5 items:\n";
for ($i = 0; $i < min(5, $total_offers); $i++) {
    $item = $items[$i];
    echo sprintf(
        "  SKU: %s | Price: %s | Price_old: %s | Stock: %s | Available: %s\n",
        $item['sku'] ?: 'null',
        $item['price'] ?: 'null',
        $item['price_old'] ?: 'null',
        $item['stock_quantity'] ?: 'null',
        $item['available'] === null ? 'null' : ($item['available'] ? 'true' : 'false')
    );
}

echo "\nStatistics:\n";
echo "Items with missing SKU: {$missing_sku}\n";
echo "Items with price_old set: {$has_price_old}\n";
echo "Items with stock_quantity = 0: {$zero_stock}\n";
echo "Items where available = false: {$not_available}\n";

echo "\n=== Test completed ===\n";
?>