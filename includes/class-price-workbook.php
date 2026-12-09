<?php
/** Bounded XLSX price-list exchange; no executable spreadsheet formulas. @package MRN_Price_Engine */
namespace MRNPE\Price_Engine;

final class Price_Workbook {
	public const HEADERS = array(
		'product_id' => 'شناسه محصول', 'sku' => 'کد محصول', 'name' => 'نام محصول',
		'pricing' => 'روش قیمت‌گذاری', 'currency' => 'واحد پول',
		'regular_price' => 'قیمت عادی فعلی', 'sale_price' => 'قیمت ویژه فعلی',
		'base_amount' => 'مقدار پایه فعلی', 'profile' => 'الگوی قیمت',
		'new_regular_price' => 'قیمت عادی جدید', 'new_sale_price' => 'قیمت ویژه جدید',
		'new_base_amount' => 'مقدار پایه جدید', 'revision' => 'نسخه ردیف',
	);
	public const MAX_ROWS = 50000;

	public static function available(): bool {
		return class_exists( '\ZipArchive' ) && class_exists( '\XMLReader' ) && class_exists( '\DOMDocument' );
	}

	private static function xml( string $value ): string {
		return htmlspecialchars( preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $value ) ?? '', ENT_XML1 | ENT_QUOTES, 'UTF-8' );
	}

	/** Strings, including SKUs beginning with =, always remain literal text. */
	public static function write( string $path, iterable $rows ): void {
		if ( ! self::available() ) {
			throw new \RuntimeException( 'برای اکسل، افزونه‌های PHP ZIP و XML باید فعال باشند.' );
		}
		$sheet = tempnam( sys_get_temp_dir(), 'mrnpe-sheet-' );
		$stream = fopen( $sheet, 'wb' );
		$zip = new \ZipArchive();
		$opened = false;
		try {
			fwrite( $stream, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetViews><sheetView workbookViewId="0" rightToLeft="1"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><cols><col min="1" max="13" width="23" customWidth="1"/><col min="3" max="3" width="44" customWidth="1"/></cols><sheetData>' );
			$index = 0;
			$emit = static function ( array $row, bool $header ) use ( $stream, &$index ): void {
				++$index;
				fwrite( $stream, '<row r="' . $index . '">' );
				foreach ( array_keys( self::HEADERS ) as $column => $key ) {
					$value = $row[ $key ] ?? '';
					$ref = chr( 65 + $column ) . $index;
					$style = $header ? 1 : ( str_starts_with( $key, 'new_' ) ? 2 : 0 );
					if ( is_int( $value ) || is_float( $value ) ) {
						fwrite( $stream, '<c r="' . $ref . '" s="' . $style . '"><v>' . self::xml( (string) $value ) . '</v></c>' );
					} else {
						fwrite( $stream, '<c r="' . $ref . '" t="inlineStr" s="' . $style . '"><is><t xml:space="preserve">' . self::xml( (string) $value ) . '</t></is></c>' );
					}
				}
				fwrite( $stream, '</row>' );
			};
			$emit( self::HEADERS, true );
			foreach ( $rows as $row ) {
				if ( $index > self::MAX_ROWS ) {
					throw new \RuntimeException( 'حداکثر ۵۰ هزار محصول در هر فایل؛ از فیلترها استفاده کنید.' );
				}
				$emit( $row, false );
			}
			fwrite( $stream, '</sheetData><autoFilter ref="A1:M' . $index . '"/></worksheet>' );
			fclose( $stream );
			$stream = null;
			if ( filesize( $sheet ) > 96 * 1024 * 1024 ) { throw new \RuntimeException( 'خروجی بسیار بزرگ است؛ از فیلترهای محصول استفاده کنید.' ); }
			if ( true !== $zip->open( $path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) ) {
				throw new \RuntimeException( 'ساخت فایل اکسل ممکن نشد.' );
			}
			$opened = true;
			$zip->addFromString( '[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>' );
			$zip->addFromString( '_rels/.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>' );
			$zip->addFromString( 'xl/workbook.xml', '<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Prices" sheetId="1" r:id="rId1"/></sheets></workbook>' );
			$zip->addFromString( 'xl/_rels/workbook.xml.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>' );
			$zip->addFromString( 'xl/styles.xml', '<?xml version="1.0"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="2"><font><sz val="11"/><name val="Arial"/></font><font><b/><color rgb="FFFFFFFF"/><sz val="11"/><name val="Arial"/></font></fonts><fills count="4"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF243B35"/><bgColor indexed="64"/></patternFill></fill><fill><patternFill patternType="solid"><fgColor rgb="FFEAF6EF"/><bgColor indexed="64"/></patternFill></fill></fills><borders count="1"><border/></borders><cellStyleXfs count="1"><xf/></cellStyleXfs><cellXfs count="3"><xf fontId="0" fillId="0" borderId="0" xfId="0"/><xf fontId="1" fillId="2" borderId="0" xfId="0" applyFill="1" applyFont="1"/><xf fontId="0" fillId="3" borderId="0" xfId="0" applyFill="1"/></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>' );
			$zip->addFile( $sheet, 'xl/worksheets/sheet1.xml' );
			if ( ! $zip->close() ) {
				throw new \RuntimeException( 'ذخیرهٔ اکسل ناموفق بود.' );
			}
			$opened = false;
			if ( filesize( $path ) > 20 * 1024 * 1024 ) { throw new \RuntimeException( 'فایل خروجی بیش از ۲۰ مگابایت است؛ از فیلترها استفاده کنید.' ); }
		} finally {
			if ( is_resource( $stream ) ) { fclose( $stream ); }
			if ( $opened ) { $zip->close(); }
			if ( is_file( $sheet ) ) { unlink( $sheet ); }
		}
	}

	private static function document( string $xml ): \DOMDocument {
		if ( preg_match( '/<!DOCTYPE|<!ENTITY/i', $xml ) ) {
			throw new \RuntimeException( 'XML خارجی در فایل مجاز نیست.' );
		}
		$document = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		try {
			if ( ! $document->loadXML( $xml, LIBXML_NONET ) ) {
				throw new \RuntimeException( 'ساختار اکسل معتبر نیست.' );
			}
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );
		}
		return $document;
	}

	public static function read( string $path ): \Generator {
		if ( ! self::available() || filesize( $path ) > 20 * 1024 * 1024 ) {
			throw new \RuntimeException( 'اکسل XLSX حداکثر ۲۰ مگابایت و پشتیبانی ZIP/XML لازم است.' );
		}
		$zip = new \ZipArchive();
		if ( true !== $zip->open( $path ) ) { throw new \RuntimeException( 'فایل XLSX معتبر نیست.' ); }
		$sheet_path = null;
		$reader = null;
		$previous_errors = null;
		try {
			$total = 0;
			if ( $zip->numFiles > 1000 ) { throw new \RuntimeException( 'تعداد اجزای اکسل بیش از حد است.' ); }
			for ( $i = 0; $i < $zip->numFiles; ++$i ) {
				$entry = $zip->statIndex( $i );
				$total += $entry['size'];
				if ( $total > 128 * 1024 * 1024 || $entry['size'] > 96 * 1024 * 1024 || ( 'xl/sharedStrings.xml' === $entry['name'] && $entry['size'] > 8 * 1024 * 1024 ) || preg_match( '/vbaProject|externalLinks|connections\.xml/i', $entry['name'] ) ) {
					throw new \RuntimeException( 'فایل بسیار بزرگ است یا اتصال خارجی دارد.' );
				}
			}
			$workbook = self::document( (string) $zip->getFromName( 'xl/workbook.xml' ) );
			$first = $workbook->getElementsByTagNameNS( '*', 'sheet' )->item( 0 );
			if ( ! $first ) { throw new \RuntimeException( 'برگهٔ قیمت پیدا نشد.' ); }
			$id = $first->getAttributeNS( 'http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id' );
			$rels = self::document( (string) $zip->getFromName( 'xl/_rels/workbook.xml.rels' ) );
			$target = '';
			foreach ( $rels->getElementsByTagNameNS( '*', 'Relationship' ) as $rel ) {
				if ( $rel->getAttribute( 'Id' ) === $id && 'External' !== $rel->getAttribute( 'TargetMode' ) ) { $target = $rel->getAttribute( 'Target' ); }
			}
			$target = str_starts_with( $target, '/' ) ? ltrim( $target, '/' ) : 'xl/' . $target;
			if ( ! preg_match( '#^xl/worksheets/[a-zA-Z0-9_-]+\.xml$#D', $target ) ) { throw new \RuntimeException( 'مسیر برگه معتبر نیست.' ); }
			$strings = array();
			$shared = $zip->getFromName( 'xl/sharedStrings.xml' );
			if ( false !== $shared ) {
				$document = self::document( $shared );
				foreach ( $document->getElementsByTagNameNS( '*', 'si' ) as $item ) {
					$text = '';
					foreach ( $item->getElementsByTagNameNS( '*', 't' ) as $part ) { $text .= $part->textContent; }
					$strings[] = $text;
				}
			}
			$source = $zip->getStream( $target );
			if ( ! $source ) { throw new \RuntimeException( 'برگهٔ قیمت پیدا نشد.' ); }
			$sheet_path = tempnam( sys_get_temp_dir(), 'mrnpe-read-' );
			$output = fopen( $sheet_path, 'wb' );
			$bytes = stream_copy_to_stream( $source, $output, 96 * 1024 * 1024 + 1 );
			fclose( $source ); fclose( $output );
			if ( ! $bytes || $bytes > 96 * 1024 * 1024 ) { throw new \RuntimeException( 'برگهٔ قیمت بیش از حد بزرگ است.' ); }
			$reader = new \XMLReader();
			$previous_errors = libxml_use_internal_errors( true );
			$reader->open( $sheet_path, null, LIBXML_NONET );
			$reader->setParserProperty( \XMLReader::LOADDTD, false );
			$reader->setParserProperty( \XMLReader::SUBST_ENTITIES, false );
			$headers = null;
			$count = 0;
			while ( $reader->read() ) {
				if ( in_array( $reader->nodeType, array( \XMLReader::DOC_TYPE, \XMLReader::ENTITY_REF ), true ) ) { throw new \RuntimeException( 'تعریف موجودیت یا XML خارجی مجاز نیست.' ); }
				if ( \XMLReader::ELEMENT !== $reader->nodeType || 'row' !== $reader->localName ) { continue; }
				if ( ++$count > self::MAX_ROWS + 1 ) { throw new \RuntimeException( 'حداکثر ۵۰ هزار ردیف در هر فایل مجاز است.' ); }
				$row = self::document( $reader->readOuterXml() );
				$values = array();
				foreach ( $row->getElementsByTagNameNS( '*', 'c' ) as $cell ) {
					if ( $cell->getElementsByTagNameNS( '*', 'f' )->length || in_array( $cell->getAttribute( 't' ), array( 'e', 'b' ), true ) ) { throw new \RuntimeException( 'سلول فرمول، خطا یا منطقی مجاز نیست؛ مقادیر را به‌صورت عدد یا متن ذخیره کنید.' ); }
					if ( ! preg_match( '/^([A-Z]{1,2})[1-9]\d*$/D', $cell->getAttribute( 'r' ), $match ) ) { throw new \RuntimeException( 'نشانی سلول معتبر نیست.' ); }
					$column = 0;
					foreach ( str_split( $match[1] ) as $letter ) { $column = $column * 26 + ord( $letter ) - 64; }
					if ( $column > 32 ) { throw new \RuntimeException( 'تعداد ستون‌ها بیش از حد است.' ); }
					$value = $cell->getElementsByTagNameNS( '*', 'v' )->item( 0 )?->textContent ?? '';
					if ( 's' === $cell->getAttribute( 't' ) ) { $value = $strings[ (int) $value ] ?? ''; }
					if ( 'inlineStr' === $cell->getAttribute( 't' ) ) {
						$value = '';
						foreach ( $cell->getElementsByTagNameNS( '*', 't' ) as $part ) { $value .= $part->textContent; }
					}
					if ( strlen( $value ) > 8192 ) { throw new \RuntimeException( 'محتوای سلول بسیار طولانی است.' ); }
					$values[ $column ] = trim( $value );
				}
				if ( null === $headers ) {
					$headers = array();
					foreach ( $values as $column => $value ) {
						$key = array_search( $value, self::HEADERS, true );
						if ( false === $key || in_array( $key, $headers, true ) ) { throw new \RuntimeException( 'عنوان ستون‌ها را تغییر ندهید.' ); }
						$headers[ $column ] = $key;
					}
					if ( count( $headers ) !== count( self::HEADERS ) ) { throw new \RuntimeException( 'ستون‌های فایل ناقص است؛ از خروجی افزونه استفاده کنید.' ); }
					continue;
				}
				if ( ! array_filter( $values, static fn( $value ) => '' !== $value ) ) { continue; }
				$result = array();
				foreach ( $headers as $column => $key ) { $result[ $key ] = $values[ $column ] ?? ''; }
				yield $result;
			}
			if ( libxml_get_errors() ) { throw new \RuntimeException( 'ساختار برگهٔ اکسل ناقص یا خراب است.' ); }
			if ( null === $headers ) { throw new \RuntimeException( 'فایل خالی است.' ); }
		} finally {
			if ( $reader ) { $reader->close(); }
			if ( null !== $previous_errors ) { libxml_clear_errors(); libxml_use_internal_errors( $previous_errors ); }
			if ( $sheet_path && is_file( $sheet_path ) ) { unlink( $sheet_path ); }
			$zip->close();
		}
	}
}
