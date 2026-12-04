<?php

namespace Miraheze\ManageWiki\Helpers;

use MediaWiki\Config\ServiceOptions;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Logging\ManualLogEntry;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Status\Status;
use MediaWiki\User\ActorStoreFactory;
use MediaWiki\User\CentralId\CentralIdLookup;
use MediaWiki\User\Registration\UserRegistrationLookup;
use MediaWiki\User\User;
use MediaWiki\User\UserGroupManagerFactory;
use Miraheze\CreateWiki\Hooks\CreateWikiHookRunner;
use Miraheze\CreateWiki\Services\CreateWikiDataStore;
use Miraheze\ManageWiki\ConfigNames;
use Miraheze\ManageWiki\Helpers\Factories\ModuleFactory;
use Miraheze\ManageWiki\Helpers\Utils\DatabaseUtils;
use Wikimedia\Rdbms\IDBAccessObject;
use Wikimedia\Timestamp\ConvertibleTimestamp;
use function in_array;
use function is_string;
use function mb_strtolower;
use function rawurlencode;
use function strtotime;
use function trim;
use const TS_MW;

class WikiReopener {

	public const array CONSTRUCTOR_OPTIONS = [
		ConfigNames::ReopenableClosedReasons,
	];

	public function __construct(
		private readonly DatabaseUtils $databaseUtils,
		private readonly ActorStoreFactory $actorStoreFactory,
		private readonly CentralIdLookup $centralIdLookup,
		private readonly UserGroupManagerFactory $userGroupManagerFactory,
		private readonly UserRegistrationLookup $userRegistrationLookup,
		private readonly ModuleFactory $moduleFactory,
		private readonly ServiceOptions $options,
		private readonly ?CreateWikiDataStore $createWikiDataStore,
		private readonly ?CreateWikiHookRunner $createWikiHookRunner,
	) {
		$options->assertRequiredOptions( self::CONSTRUCTOR_OPTIONS );
	}

	public function reopen( string $dbname, User $performer ): Status {
		$dataStore = $this->createWikiDataStore;
		$hookRunner = $this->createWikiHookRunner;
		if ( $dataStore === null || $hookRunner === null ) {
			return Status::newFatal( 'disabledspecialpage-disabled' );
		}

		$registration = $this->userRegistrationLookup->getRegistration( $performer );
		if ( is_string( $registration ) &&
			$registration > ConvertibleTimestamp::convert( TS_MW, strtotime( '-2 months' ) )
		) {
			return Status::newFatal( 'managewiki-reopenwiki-accounttooyoung' );
		}

		$dbname = mb_strtolower( trim( $dbname ) );
		$dbw = $this->databaseUtils->getGlobalPrimaryDB();
		$wikiQuery = $dbw->newSelectQueryBuilder()
			->from( 'cw_wikis' )
			->where( [ 'wiki_dbname' => $dbname ] )
			->caller( __METHOD__ );
		$wiki = $wikiQuery
				->select( [ 'wiki_closed', 'wiki_closed_reason', 'wiki_locked' ] )
				->forUpdate()
				->fetchRow();
		if ( $wiki === false ) {
			return Status::newFatal( 'managewiki-error-missingwiki', $dbname );
		}

		// CreateWiki database names can be used unchanged as ManageWiki cache file names.
		$dbname = rawurlencode( $wiki->wiki_dbname );
		if ( $dbname !== $wiki->wiki_dbname ) {
			return Status::newFatal( 'managewiki-error-missingwiki', $wiki->wiki_dbname );
		}
		if ( $wiki->wiki_private && !$this->hasLocalReadRight( $performer, $dbname ) ) {
			return Status::newFatal( 'managewiki-reopenwiki-notallowed', $dbname );
		}

		$reasons = $this->options->get( ConfigNames::ReopenableClosedReasons );

		// Check the state in the write so a concurrent lock or reopening wins if it commits first.
		$dbw->newUpdateQueryBuilder()
			->update( 'cw_wikis' )
			->set( [ 'wiki_closed' => 0, 'wiki_closed_timestamp' => null, 'wiki_closed_reason' => null ] )
			->where( [
				'wiki_dbname' => $dbname,
				'wiki_closed' => 1,
				'wiki_closed_reason' => $reasons,
				'wiki_locked' => 0,
			] )
			->caller( __METHOD__ )
			->execute();

		if ( $dbw->affectedRows() === 0 ) {
			$wiki = $wikiQuery
				->select( [ 'wiki_closed', 'wiki_closed_reason', 'wiki_locked' ] )
				->forUpdate()
				->fetchRow();
			return match ( true ) {
				$wiki === false => Status::newFatal( 'managewiki-error-missingwiki', $dbname ),
				(bool)$wiki->wiki_locked => Status::newFatal( 'managewiki-mwlocked' ),
				!(bool)$wiki->wiki_closed => Status::newFatal( 'managewiki-reopenwiki-notclosed', $dbname ),
				!in_array( $wiki->wiki_closed_reason, $reasons, true ) =>
					Status::newFatal( 'managewiki-reopenwiki-wrongreason', $dbname ),
				default => Status::newFatal( 'managewiki-reopenwiki-statechanged', $dbname ),
			};
		}

		$logEntry = new ManualLogEntry( 'managewiki', 'reopen' );
		$logEntry->setPerformer( $performer );
		$logEntry->setTarget( SpecialPage::getTitleFor( 'ManageWiki', "core/$dbname" ) );
		$logEntry->setParameters( [ '4::wiki' => $dbname ] );
		$logEntry->publish( $logEntry->insert() );

		// The database lists and ManageWiki cache must reflect the committed state.
		DeferredUpdates::addCallableUpdate(
			static function () use ( $dataStore, $hookRunner, $dbname ): void {
				$dataStore->resetDatabaseLists( isNewChanges: true );
				$hookRunner->onCreateWikiStateOpen( $dbname );
				$hookRunner->onCreateWikiRemoteWikiCommit( $dbname );
			},
			DeferredUpdates::PRESEND,
			$dbw
		);

		return Status::newGood();
	}

	private function hasLocalReadRight( User $performer, string $dbname ): bool {
		if ( $performer->isLocked() || !$this->centralIdLookup->isAttached( $performer ) ||
			!$this->centralIdLookup->isAttached( $performer, $dbname )
		) {
			return false;
		}

		$localUser = $this->actorStoreFactory->getUserIdentityLookup( $dbname )
			->getUserIdentityByName( $performer->getName(), IDBAccessObject::READ_LATEST );
		if ( $localUser === null || !$localUser->isRegistered() ) {
			return false;
		}

		$groups = $this->userGroupManagerFactory->getUserGroupManager( $dbname )
			->getUserEffectiveGroups( $localUser, IDBAccessObject::READ_LATEST );
		$permissions = $this->moduleFactory->permissions( $dbname )->getCachedData( true );
		foreach ( $groups as $group ) {
			if ( in_array( 'read', $permissions[$group]['permissions'] ?? [], true ) ) {
				return true;
			}
		}

		return false;
	}
}
