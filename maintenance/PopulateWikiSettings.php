<?php

namespace Miraheze\ManageWiki\Maintenance;

use MediaWiki\MainConfigNames;
use MediaWiki\Maintenance\Maintenance;
use Miraheze\ManageWiki\Helpers\Factories\ModuleFactory;
use function array_pad;
use function count;
use function explode;
use function file;
use function implode;
use function is_numeric;
use function json_decode;
use function json_last_error;
use function json_last_error_msg;
use function str_contains;
use function str_replace;
use function var_export;
use const JSON_ERROR_NONE;

class PopulateWikiSettings extends Maintenance {

	private ModuleFactory $moduleFactory;

	public function __construct() {
		parent::__construct();

		$this->addOption( 'setting', 'The setting variable minus the $.', true, true, multiOccurrence: true );
		$this->addOption( 'sourcelist', 'File in format of "wikidb|value" for the setting above.', false, true );
		$this->addOption(
			'value',
			'Set the setting to this value on the local wiki, or on all wikis with --all-wikis. ' .
				'Requires --execute.',
			false, true
		);
		$this->addOption(
			'json',
			'Parse setting values as JSON. Only needed for multi-value settings.'
		);
		$this->addOption( 'remove', 'Removes setting listed with --setting.' );
		$this->addOption( 'all-wikis', 'Apply to all wikis. Only valid with --remove or --value.' );
		$this->addOption( 'execute', 'Confirm execution. Required if using --all-wikis or --value.' );

		$this->requireExtension( 'ManageWiki' );
	}

	private function initServices(): void {
		$services = $this->getServiceContainer();
		$this->moduleFactory = $services->get( 'ManageWikiModuleFactory' );
	}

	public function execute(): void {
		$this->initServices();

		$settings = $this->getOption( 'setting' );
		if ( $this->hasOption( 'remove' ) ) {
			$settingsList = implode( ', ', $settings );
			if ( $this->hasOption( 'all-wikis' ) ) {
				if ( !$this->hasOption( 'execute' ) ) {
					$this->fatalError( 'You must use --execute when using --remove with --all-wikis.', 2 );
				}

				$dbnames = $this->getConfig()->get( MainConfigNames::LocalDatabases );
				foreach ( $dbnames as $dbname ) {
					$mwSettings = $this->moduleFactory->settings( $dbname );
					$mwSettings->remove( $settings, default: null );
					$mwSettings->commit();
					$this->output( "Removed $settingsList from $dbname\n" );
				}

				$this->output( "Removed $settingsList from all wikis.\n" );
				return;
			}

			// Local only
			$mwSettings = $this->moduleFactory->settingsLocal();
			$mwSettings->remove( $settings, default: null );
			$mwSettings->commit();
			$this->output( "Removed $settingsList from local wiki.\n" );
			return;
		}

		if ( count( $settings ) > 1 ) {
			$this->fatalError( 'Multiple --setting values are only supported with --remove.' );
		}

		$setting = $settings[0];

		if ( $this->hasOption( 'value' ) ) {
			if ( !$this->hasOption( 'execute' ) ) {
				$this->fatalError( 'You must use --execute when using --value.', 2 );
			}

			$value = $this->parseValue( $this->getOption( 'value' ), 'local wiki' );

			if ( $this->hasOption( 'all-wikis' ) ) {
				$dbnames = $this->getConfig()->get( MainConfigNames::LocalDatabases );
			} else {
				$dbnames = [ $this->getConfig()->get( MainConfigNames::DBname ) ];
			}

			foreach ( $dbnames as $dbname ) {
				$mwSettings = $this->moduleFactory->settings( $dbname );
				$mwSettings->modify( [ $setting => $value ], default: null );
				$mwSettings->commit();
				$this->output( "Set $setting to " . var_export( $value, true ) . " on $dbname\n" );
			}

			return;
		}

		if ( !$this->hasOption( 'sourcelist' ) ) {
			$this->fatalError( 'You must provide --sourcelist or --value when not using --remove' );
		}

		$settingSource = file( $this->getOption( 'sourcelist' ) );
		foreach ( $settingSource as $input ) {
			$wikidb = explode( '|', $input, 2 );
			[ $dbname, $settingValue ] = array_pad( $wikidb, 2, '' );

			$value = $this->parseValue( str_replace( "\n", '', $settingValue ), $dbname );

			$mwSettings = $this->moduleFactory->settings( $dbname );
			$mwSettings->modify( [ $setting => $value ], default: null );
			$mwSettings->commit();

			$this->output( "Set $setting to " . var_export( $value, true ) . " on $dbname\n" );
		}
	}

	private function parseValue( string $value, string $context ): mixed {
		if ( $this->hasOption( 'json' ) ) {
			$decoded = json_decode( $value, true );
			if ( json_last_error() !== JSON_ERROR_NONE ) {
				$this->fatalError( "Invalid JSON for $context: " . json_last_error_msg() );
			}

			return $decoded;
		}

		if ( $value === 'true' ) {
			return true;
		}

		if ( $value === 'false' ) {
			return false;
		}

		if ( is_numeric( $value ) ) {
			return str_contains( $value, '.' ) ? (float)$value : (int)$value;
		}

		return $value;
	}
}

// @codeCoverageIgnoreStart
return PopulateWikiSettings::class;
// @codeCoverageIgnoreEnd
