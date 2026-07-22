<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ACC_XLSX_Exporter {
	public static function stream_scan_export( array $site, array $scan, array $violations ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'acc_xlsx_zip_missing', __( 'Excel export requires the PHP ZipArchive extension.', 'accessibility-scan-manager' ) );
		}

		$workbook = self::build_workbook( $site, $scan, $violations );
		$file     = wp_tempnam( 'acc-scan-export-' );

		if ( empty( $file ) ) {
			return new WP_Error( 'acc_xlsx_temp_file_failed', __( 'A temporary Excel export file could not be created.', 'accessibility-scan-manager' ) );
		}

		$zip = new ZipArchive();

		if ( true !== $zip->open( $file, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			wp_delete_file( $file );

			return new WP_Error( 'acc_xlsx_zip_open_failed', __( 'The Excel export file could not be opened for writing.', 'accessibility-scan-manager' ) );
		}

		self::write_package( $zip, $workbook );
		$zip->close();

		if ( ! is_readable( $file ) ) {
			wp_delete_file( $file );

			return new WP_Error( 'acc_xlsx_unreadable', __( 'The Excel export file could not be read after creation.', 'accessibility-scan-manager' ) );
		}

		$filename = self::build_export_filename( $site, $scan );

		nocache_headers();
		header( 'Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Content-Length: ' . filesize( $file ) );
		header( 'X-Content-Type-Options: nosniff' );

		readfile( $file );
		wp_delete_file( $file );
		exit;
	}

	private static function build_workbook( array $site, array $scan, array $violations ) {
		$rule_groups = self::group_violations_by_rule( $violations );
		$sheets      = array(
			array(
				'name' => 'Summary',
				'rows' => self::build_summary_rows( $site, $scan, $violations ),
			),
		);

		$used_sheet_names = array( 'Summary' );

		foreach ( $rule_groups as $rule_id => $rows ) {
			$sheets[] = array(
				'name' => self::build_unique_sheet_name( $rule_id, $used_sheet_names ),
				'rows' => self::build_rule_rows( $rows ),
			);
		}

		return $sheets;
	}

	private static function build_summary_rows( array $site, array $scan, array $violations ) {
		$summary_rows = array(
			array( 'Accessibility Scan Export' ),
			array(),
			array( 'Website Name', self::string_value( $site['name'] ?? '' ) ),
			array( 'Website URL', self::string_value( $site['base_url'] ?? '' ) ),
			array( 'Scan Completed', self::string_value( $scan['finished_at'] ?? '' ) ),
			array( 'Scan Mode', self::string_value( $scan['scan_mode'] ?? '' ) ),
			array( 'Scan ID', self::string_value( $scan['id'] ?? '' ) ),
			array(),
			array( 'Summary' ),
			array( 'Total Violations', (string) count( $violations ) ),
			array(),
			array( 'Rule ID', 'Impact', 'Classification', 'Occurrences', 'Affected Pages' ),
		);

		foreach ( self::build_violation_summary_rows( $violations ) as $row ) {
			$summary_rows[] = $row;
		}

		return $summary_rows;
	}

	private static function build_violation_summary_rows( array $violations ) {
		$summaries = array();

		foreach ( $violations as $violation ) {
			$rule_id        = self::string_value( $violation['rule_id'] ?? '' );
			$impact         = self::format_impact( $violation['impact'] ?? '' );
			$classification = ACC_Violation_Classification::derive_display_classification( $violation['tags_json'] ?? '' );
			$key            = $rule_id . '|' . $impact . '|' . $classification;
			$page_url       = self::get_page_display_url( $violation );

			if ( ! isset( $summaries[ $key ] ) ) {
				$summaries[ $key ] = array(
					'rule_id'        => $rule_id,
					'impact'         => $impact,
					'classification' => $classification,
					'occurrences'    => 0,
					'pages'          => array(),
				);
			}

			$summaries[ $key ]['occurrences']++;

			if ( '' !== $page_url ) {
				$summaries[ $key ]['pages'][ $page_url ] = true;
			}
		}

		$rows = array();

		foreach ( $summaries as $summary ) {
			$rows[] = array(
				$summary['rule_id'],
				$summary['impact'],
				$summary['classification'],
				(string) $summary['occurrences'],
				(string) count( $summary['pages'] ),
			);
		}

		return $rows;
	}

	private static function build_rule_rows( array $violations ) {
		$rows = array(
			array(
				'Rule ID',
				'Impact',
				'Classification',
				'Scan State',
				'Violation ID',
				'Page URL',
				'First Seen',
				'Last Seen',
				'Description',
				'Help',
				'Help URL',
				'Selector',
				'HTML Snippet',
				'Fingerprint',
			),
		);

		foreach ( $violations as $violation ) {
			$rows[] = array(
				self::string_value( $violation['rule_id'] ?? '' ),
				self::format_impact( $violation['impact'] ?? '' ),
				ACC_Violation_Classification::derive_display_classification( $violation['tags_json'] ?? '' ),
				self::get_violation_scan_state_label( $violation ),
				self::string_value( $violation['id'] ?? '' ),
				self::get_page_display_url( $violation ),
				self::string_value( $violation['first_seen_at'] ?? '' ),
				self::string_value( $violation['last_seen_at'] ?? '' ),
				self::string_value( $violation['description'] ?? '' ),
				self::string_value( $violation['help'] ?? '' ),
				self::string_value( $violation['help_url'] ?? '' ),
				self::format_target_json_for_display( $violation['target_json'] ?? '' ),
				self::string_value( $violation['html_snippet'] ?? '' ),
				self::string_value( $violation['fingerprint'] ?? '' ),
			);
		}

		return $rows;
	}

	private static function write_package( ZipArchive $zip, array $sheets ) {
		$zip->addFromString( '[Content_Types].xml', self::build_content_types_xml( count( $sheets ) ) );
		$zip->addFromString( '_rels/.rels', self::build_root_relationships_xml() );
		$zip->addFromString( 'xl/workbook.xml', self::build_workbook_xml( $sheets ) );
		$zip->addFromString( 'xl/_rels/workbook.xml.rels', self::build_workbook_relationships_xml( count( $sheets ) ) );
		$zip->addFromString( 'xl/styles.xml', self::build_styles_xml() );

		foreach ( $sheets as $index => $sheet ) {
			$zip->addFromString( 'xl/worksheets/sheet' . ( $index + 1 ) . '.xml', self::build_worksheet_xml( $sheet['rows'] ) );
		}
	}

	private static function build_content_types_xml( $sheet_count ) {
		$overrides = '';

		for ( $index = 1; $index <= $sheet_count; $index++ ) {
			$overrides .= '<Override PartName="/xl/worksheets/sheet' . $index . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
		}

		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
			. '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
			. '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
			. '<Default Extension="xml" ContentType="application/xml"/>'
			. '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
			. '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
			. $overrides
			. '</Types>';
	}

	private static function build_root_relationships_xml() {
		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
			. '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
			. '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
			. '</Relationships>';
	}

	private static function build_workbook_xml( array $sheets ) {
		$sheet_xml = '';

		foreach ( $sheets as $index => $sheet ) {
			$sheet_number = $index + 1;
			$sheet_xml   .= '<sheet name="' . self::xml_attr( $sheet['name'] ) . '" sheetId="' . $sheet_number . '" r:id="rId' . $sheet_number . '"/>';
		}

		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
			. '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
			. '<sheets>' . $sheet_xml . '</sheets>'
			. '</workbook>';
	}

	private static function build_workbook_relationships_xml( $sheet_count ) {
		$relationships = '';

		for ( $index = 1; $index <= $sheet_count; $index++ ) {
			$relationships .= '<Relationship Id="rId' . $index . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $index . '.xml"/>';
		}

		$relationships .= '<Relationship Id="rId' . ( $sheet_count + 1 ) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';

		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
			. '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
			. $relationships
			. '</Relationships>';
	}

	private static function build_styles_xml() {
		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
			. '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
			. '<fonts count="1"><font><sz val="11"/><name val="Calibri"/></font></fonts>'
			. '<fills count="1"><fill><patternFill patternType="none"/></fill></fills>'
			. '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
			. '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
			. '<cellXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/></cellXfs>'
			. '</styleSheet>';
	}

	private static function build_worksheet_xml( array $rows ) {
		$sheet_data = '';

		foreach ( $rows as $row_index => $row ) {
			$row_number = $row_index + 1;
			$cells      = '';

			foreach ( $row as $column_index => $value ) {
				$cell_ref = self::column_name( $column_index + 1 ) . $row_number;
				$cells   .= '<c r="' . $cell_ref . '" t="inlineStr"><is><t>' . self::xml_text( self::string_value( $value ) ) . '</t></is></c>';
			}

			$sheet_data .= '<row r="' . $row_number . '">' . $cells . '</row>';
		}

		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
			. '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
			. '<sheetViews><sheetView workbookViewId="0"/></sheetViews>'
			. '<sheetData>' . $sheet_data . '</sheetData>'
			. '</worksheet>';
	}

	private static function group_violations_by_rule( array $violations ) {
		$groups = array();

		foreach ( $violations as $violation ) {
			$rule_id = self::string_value( $violation['rule_id'] ?? __( 'Unknown Rule', 'accessibility-scan-manager' ) );

			if ( '' === $rule_id ) {
				$rule_id = __( 'Unknown Rule', 'accessibility-scan-manager' );
			}

			if ( ! isset( $groups[ $rule_id ] ) ) {
				$groups[ $rule_id ] = array();
			}

			$groups[ $rule_id ][] = $violation;
		}

		ksort( $groups, SORT_NATURAL | SORT_FLAG_CASE );

		return $groups;
	}

	private static function build_unique_sheet_name( $rule_id, array &$used_sheet_names ) {
		$base = preg_replace( '/[\[\]\:\*\?\/\\\\]/', '-', self::string_value( $rule_id ) );
		$base = trim( preg_replace( '/\s+/', ' ', $base ) );
		$base = trim( $base, "'" );

		if ( '' === $base ) {
			$base = __( 'Rule', 'accessibility-scan-manager' );
		}

		$base = substr( $base, 0, 31 );
		$name = $base;
		$suffix = 2;

		while ( in_array( $name, $used_sheet_names, true ) ) {
			$suffix_text = ' ' . $suffix;
			$name        = substr( $base, 0, 31 - strlen( $suffix_text ) ) . $suffix_text;
			$suffix++;
		}

		$used_sheet_names[] = $name;

		return $name;
	}

	private static function build_export_filename( array $site, array $scan ) {
		$site_name = sanitize_title( self::string_value( $site['name'] ?? 'site' ) );

		if ( '' === $site_name ) {
			$site_name = 'site';
		}

		return $site_name . '-scan-' . absint( $scan['id'] ?? 0 ) . '.xlsx';
	}

	private static function get_page_display_url( array $row ) {
		if ( ! empty( $row['url'] ) ) {
			return self::string_value( $row['url'] );
		}

		return self::string_value( $row['normalized_url'] ?? '' );
	}

	private static function format_target_json_for_display( $target_json ) {
		$decoded = json_decode( (string) $target_json, true );

		if ( is_array( $decoded ) ) {
			return implode( ', ', array_map( 'strval', $decoded ) );
		}

		return self::string_value( $target_json );
	}

	private static function get_violation_scan_state_label( array $violation ) {
		if ( 'Resolved' === (string) ( $violation['workflow_status'] ?? '' ) ) {
			return __( 'Resolved', 'accessibility-scan-manager' );
		}

		$first_seen = (string) ( $violation['first_seen_at'] ?? '' );
		$last_seen  = (string) ( $violation['last_seen_at'] ?? '' );

		if ( '' !== $first_seen && '' !== $last_seen && $first_seen !== $last_seen ) {
			return __( 'Persistent', 'accessibility-scan-manager' );
		}

		return __( 'New', 'accessibility-scan-manager' );
	}

	private static function format_impact( $impact ) {
		$impact = self::string_value( $impact );

		if ( '' === $impact || 'unknown' === $impact ) {
			return __( 'Unknown', 'accessibility-scan-manager' );
		}

		return ucfirst( $impact );
	}

	private static function column_name( $column_number ) {
		$name = '';

		while ( $column_number > 0 ) {
			$remainder     = ( $column_number - 1 ) % 26;
			$name          = chr( 65 + $remainder ) . $name;
			$column_number = (int) floor( ( $column_number - 1 ) / 26 );
		}

		return $name;
	}

	private static function string_value( $value ) {
		if ( null === $value ) {
			return '';
		}

		if ( is_scalar( $value ) ) {
			return (string) $value;
		}

		return wp_json_encode( $value );
	}

	private static function xml_text( $value ) {
		return htmlspecialchars( self::strip_invalid_xml_chars( $value ), ENT_XML1 | ENT_COMPAT, 'UTF-8' );
	}

	private static function xml_attr( $value ) {
		return htmlspecialchars( self::strip_invalid_xml_chars( $value ), ENT_XML1 | ENT_QUOTES, 'UTF-8' );
	}

	private static function strip_invalid_xml_chars( $value ) {
		$stripped = preg_replace( '/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}]/u', '', (string) $value );

		return null === $stripped ? '' : $stripped;
	}
}
