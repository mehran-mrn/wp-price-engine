<?php
declare(strict_types=1);
require_once dirname( __DIR__ ) . '/includes/class-price-workbook.php';
use MRNPE\Price_Engine\Price_Workbook as Workbook;
function check( bool $value, string $message ): void { if ( ! $value ) { throw new RuntimeException( $message ); } }
$path = tempnam( sys_get_temp_dir(), 'mrnpe-xlsx-test-' );
try {
	$row = array_fill_keys( array_keys( Workbook::HEADERS ), '' );
	$row = array_merge( $row, array( 'product_id' => 42, 'sku' => '=00123', 'name' => 'طلا & <نمونه>', 'currency' => 'IRT', 'new_regular_price' => 0, 'revision' => str_repeat( 'a', 64 ) ) );
	Workbook::write( $path, array( $row ) );
	$read = iterator_to_array( Workbook::read( $path ) );
	check( count( $read ) === 1 && $read[0]['product_id'] === '42', 'ID round trip' );
	check( $read[0]['sku'] === '=00123', 'SKU must remain a literal string' );
	check( $read[0]['new_regular_price'] === '0' && $read[0]['new_sale_price'] === '', 'Zero and blank must remain distinct' );
	check( $read[0]['name'] === 'طلا & <نمونه>', 'Persian XML round trip' );
	$zip = new ZipArchive(); $zip->open( $path );
	$sheet = $zip->getFromName( 'xl/worksheets/sheet1.xml' );
	$zip->addFromString( 'xl/worksheets/sheet1.xml', str_replace( '<v>42</v>', '<f>40+2</f><v>42</v>', $sheet ) ); $zip->close();
	$rejected = false; try { iterator_to_array( Workbook::read( $path ) ); } catch ( RuntimeException $error ) { $rejected = true; }
	check( $rejected, 'Executable cell formula accepted' );
	Workbook::write( $path, array( $row ) );
	$zip->open( $path ); $zip->addFromString( 'xl/externalLinks/externalLink1.xml', '<x/>' ); $zip->close();
	$rejected = false; try { iterator_to_array( Workbook::read( $path ) ); } catch ( RuntimeException $error ) { $rejected = true; }
	check( $rejected, 'External links accepted' );
	echo "Price workbook tests passed.\n";
} finally { unlink( $path ); }
