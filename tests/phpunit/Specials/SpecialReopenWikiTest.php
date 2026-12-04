<?php

namespace Miraheze\ManageWiki\Tests\Specials;

use MediaWiki\Config\ServiceOptions;
use MediaWiki\Request\FauxRequest;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Tests\Specials\SpecialPageTestBase;
use MediaWiki\User\ActorStoreFactory;
use MediaWiki\User\CentralId\CentralIdLookup;
use MediaWiki\User\User;
use MediaWiki\User\UserGroupManager;
use MediaWiki\User\UserGroupManagerFactory;
use MediaWiki\User\UserIdentity;
use MediaWiki\User\UserIdentityLookup;
use MediaWiki\User\UserIdentityValue;
use Miraheze\CreateWiki\Hooks\CreateWikiHookRunner;
use Miraheze\CreateWiki\Services\CreateWikiDataStore;
use Miraheze\ManageWiki\ConfigNames;
use Miraheze\ManageWiki\Helpers\WikiReopener;
use stdClass;
use function strtotime;
use const CACHE_HASH;

/**
 * @covers \Miraheze\ManageWiki\Specials\SpecialReopenWiki
 * @covers \Miraheze\ManageWiki\Helpers\WikiReopener
 * @group Database
 */
class SpecialReopenWikiTest extends SpecialPageTestBase {

	private const string TARGET_WIKI = 'reopentestwiki';

	protected function setUp(): void {
		parent::setUp();
		if ( !$this->getServiceContainer()->getExtensionRegistry()->isLoaded( 'CreateWiki' ) ) {
			$this->markTestSkipped( 'CreateWiki is required.' );
		}
		$this->setMainCache( CACHE_HASH );
		$this->overrideConfigValues( [
			ConfigNames::EnableReopenWiki => true,
			ConfigNames::ReopenableClosedReasons => [ 'inactivity' ],
		] );
		$this->insertWiki( self::TARGET_WIKI, private: false, reason: 'inactivity' );
	}

	protected function newSpecialPage(): SpecialPage {
		$page = $this->getServiceContainer()->getSpecialPageFactory()->getPage( 'ReopenWiki' );
		$this->assertNotNull( $page );
		return $page;
	}

	public function testReopensClosedWikiOnce(): void {
		$this->mockTargetWikiAccount( [], attached: true, dbname: self::TARGET_WIKI );
		$user = $this->getTestUser()->getUser();
		$this->setRegistration( $user, '20200101000000' );
		$form = [ 'wpdbname' => ' REOPENTESTWIKI ' ];

		[ $html ] = $this->executeSpecialPage( '', new FauxRequest( $form, true ), 'qqx', $user );
		$this->assertStringContainsString( '(managewiki-reopenwiki-success)', $html );
		$wiki = $this->getWikiState( self::TARGET_WIKI );
		$this->assertSame( 0, (int)$wiki->wiki_closed );
		$this->assertNull( $wiki->wiki_closed_timestamp );
		$this->assertSame( 1, $this->countReopenLogs() );

		[ $html ] = $this->executeSpecialPage( '', new FauxRequest( $form, true ), 'qqx', $user );
		$this->assertStringContainsString( '(managewiki-reopenwiki-notclosed', $html );
		$this->assertSame( 1, $this->countReopenLogs() );
	}

	public function testRequiresAccountOfMinimumAge(): void {
		$this->mockTargetWikiAccount( [], attached: true, dbname: self::TARGET_WIKI );
		$user = $this->getTestUser()->getUser();
		$this->setRegistration( $user, (string)strtotime( '-1 month' ) );

		[ $html ] = $this->executeSpecialPage( '', new FauxRequest( [ 'wpdbname' => self::TARGET_WIKI ], true ),
			'qqx', $user );

		$this->assertStringContainsString( '(managewiki-reopenwiki-accounttooyoung)', $html );
		$this->assertSame( 1, (int)$this->getWikiState( self::TARGET_WIKI )->wiki_closed );
		$this->assertSame( 0, $this->countReopenLogs() );
	}

	public function testLimitsReopeningsPerUser(): void {
		$this->mockTargetWikiAccount( [], attached: true, dbname: self::TARGET_WIKI );
		$user = $this->getTestUser()->getUser();
		$this->setRegistration( $user, '20200101000000' );
		foreach ( [ 'reopentestwiki2', 'reopentestwiki3', 'reopentestwiki4' ] as $dbname ) {
			$this->insertWiki( $dbname, private: false, reason: 'inactivity' );
		}

		foreach ( [ self::TARGET_WIKI, 'reopentestwiki2', 'reopentestwiki3' ] as $dbname ) {
			[ $html ] = $this->executeSpecialPage( '', new FauxRequest( [ 'wpdbname' => $dbname ], true ),
				'qqx', $user );
			$this->assertStringContainsString( '(managewiki-reopenwiki-success)', $html );
		}

		[ $html ] = $this->executeSpecialPage( '', new FauxRequest( [ 'wpdbname' => 'reopentestwiki4' ], true ),
			'qqx', $user );
		$this->assertStringContainsString( '(actionthrottledtext)', $html );
		$this->assertSame( 1, (int)$this->getWikiState( 'reopentestwiki4' )->wiki_closed );
	}

	/** @dataProvider provideUnauthorizedTargetWikiAccounts */
	public function testPrivateWikiRequiresRightAndAccountAttachmentOnTargetWiki( array $groups, bool $attached ): void {
		$this->insertWiki( 'reopenprivatewiki', private: true, reason: 'inactivity' );
		$this->mockTargetWikiAccount( $groups, $attached, 'reopenprivatewiki' );
		$user = $this->getTestUser()->getUser();
		$this->setRegistration( $user, '20200101000000' );

		[ $html ] = $this->executeSpecialPage( '', new FauxRequest( [ 'wpdbname' => 'reopenprivatewiki' ], true ),
			'qqx', $user );

		$this->assertStringContainsString( '(managewiki-reopenwiki-notallowed', $html );
		$this->assertSame( 1, (int)$this->getWikiState( 'reopenprivatewiki' )->wiki_closed );
		$this->assertSame( 0, $this->countReopenLogs() );
	}

	public static function provideUnauthorizedTargetWikiAccounts(): iterable {
		yield 'inactivity without the right' => [ [ 'inactivity' ], true ];
		yield 'same name without attachment' => [ [ 'sysop' ], false ];
	}

	public function testReadRightOnTargetWikiPermitsReopeningPrivateWiki(): void {
		$this->insertWiki( 'reopenprivatewiki', private: true, reason: 'inactivity' );
		$this->mockTargetWikiAccount( [ 'sysop' ], attached: true, dbname: 'reopenprivatewiki' );
		$user = $this->getTestUser()->getUser();
		$this->setRegistration( $user, '20200101000000' );

		[ $html ] = $this->executeSpecialPage( '', new FauxRequest( [ 'wpdbname' => 'reopenprivatewiki' ], true ),
			'qqx', $user );

		$this->assertStringContainsString( '(managewiki-reopenwiki-success)', $html );
		$wiki = $this->getWikiState( 'reopenprivatewiki' );
		$this->assertSame( 0, (int)$wiki->wiki_closed );
		$this->assertSame( 1, (int)$wiki->wiki_private );
	}

	public function testOnlyReopensWikiClosedForConfiguredReason(): void {
		$this->mockTargetWikiAccount( [], attached: true, dbname: self::TARGET_WIKI );
		$this->insertWiki( 'reopenotherwiki', private: false, reason: 'inactivity' );
		$user = $this->getTestUser()->getUser();
		$this->setRegistration( $user, '20200101000000' );

		[ $html ] = $this->executeSpecialPage( '', new FauxRequest( [ 'wpdbname' => 'reopenotherwiki' ], true ),
			'qqx', $user );

		$this->assertStringContainsString( '(managewiki-reopenwiki-wrongreason', $html );
		$this->assertSame( 1, (int)$this->getWikiState( 'reopenotherwiki' )->wiki_closed );
		$this->assertSame( 0, $this->countReopenLogs() );
	}

	private function insertWiki( string $dbname, bool $private, string $reason ): void {
		$this->getDb()->newInsertQueryBuilder()
			->insertInto( 'cw_wikis' )
			->row( [
				'wiki_dbname' => $dbname,
				'wiki_sitename' => 'Reopening test',
				'wiki_language' => 'en',
				'wiki_creation' => '20260101000000',
				'wiki_category' => '',
				'wiki_private' => (int)$private,
				'wiki_closed' => 1,
				'wiki_closed_timestamp' => '20261101000000',
				'wiki_closed_reason' => $reason,
			] )
			->caller( __METHOD__ )
			->execute();
	}

	private function setRegistration( User $user, string $timestamp ): void {
		$this->getDb()->newUpdateQueryBuilder()
			->update( 'user' )
			->set( [ 'user_registration' => $this->getDb()->timestamp( $timestamp ) ] )
			->where( [ 'user_id' => $user->getId() ] )
			->caller( __METHOD__ )
			->execute();
		$user->clearInstanceCache();
	}

	/** @param list<string> $groups */
	private function mockTargetWikiAccount( array $groups, bool $attached, string $dbname ): void {
		$centralIdLookup = $this->createMock( CentralIdLookup::class );
		$centralIdLookup->method( 'isAttached' )->willReturnCallback(
			static fn ( UserIdentity $user, string|false $wikiId ): bool =>
				$user->isRegistered() && ( $wikiId === UserIdentity::LOCAL ||
					( $wikiId === $dbname && $attached ) )
		);
		$identityLookup = $this->createMock( UserIdentityLookup::class );
		$identityLookup->method( 'getUserIdentityByName' )->willReturnCallback(
			static fn ( string $name ): UserIdentityValue => new UserIdentityValue( 23, $name, $dbname )
		);
		$actorStoreFactory = $this->createMock( ActorStoreFactory::class );
		$actorStoreFactory->method( 'getUserIdentityLookup' )->willReturn( $identityLookup );
		$groupManager = $this->createMock( UserGroupManager::class );
		$groupManager->method( 'getUserEffectiveGroups' )->willReturn( $groups );
		$groupManagerFactory = $this->createMock( UserGroupManagerFactory::class );
		$groupManagerFactory->method( 'getUserGroupManager' )->willReturn( $groupManager );

		$services = $this->getServiceContainer();
		$this->setService( 'ManageWikiWikiReopener', new WikiReopener(
			$services->get( 'ManageWikiDatabaseUtils' ),
			$actorStoreFactory,
			$centralIdLookup,
			$groupManagerFactory,
			$services->getUserRegistrationLookup(),
			$services->get( 'ManageWikiModuleFactory' ),
			new ServiceOptions(
				WikiReopener::CONSTRUCTOR_OPTIONS,
				$services->get( 'ManageWikiConfig' )
			),
			$this->createMock( CreateWikiDataStore::class ),
			$this->createMock( CreateWikiHookRunner::class )
		) );
	}

	private function getWikiState( string $dbname ): stdClass {
		$wiki = $this->getDb()->newSelectQueryBuilder()
			->select( [ 'wiki_closed', 'wiki_closed_timestamp', 'wiki_private' ] )
			->from( 'cw_wikis' )
			->where( [ 'wiki_dbname' => $dbname ] )
			->caller( __METHOD__ )
			->fetchRow();
		$this->assertNotFalse( $wiki );
		return $wiki;
	}

	private function countReopenLogs(): int {
		return $this->getDb()->newSelectQueryBuilder()
			->from( 'logging' )
			->where( [ 'log_type' => 'managewiki', 'log_action' => 'reopen' ] )
			->caller( __METHOD__ )
			->fetchRowCount();
	}
}
