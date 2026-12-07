<?php

namespace Miraheze\ManageWiki\Specials;

use MediaWiki\Exception\ErrorPageError;
use MediaWiki\HTMLForm\HTMLForm;
use MediaWiki\Message\Message;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\SpecialPage\FormSpecialPage;
use MediaWiki\Status\Status;
use Miraheze\ManageWiki\ConfigNames;
use Miraheze\ManageWiki\Helpers\Utils\DatabaseUtils;
use Miraheze\ManageWiki\Helpers\WikiReopener;

class SpecialReopenWiki extends FormSpecialPage {

	public function __construct(
		private readonly DatabaseUtils $databaseUtils,
		private readonly ExtensionRegistry $extensionRegistry,
		private readonly WikiReopener $wikiReopener,
	) {
		parent::__construct( 'ReopenWiki' );
	}

	/**
	 * @inheritDoc
	 * @throws ErrorPageError
	 */
	public function execute( $par ): void {
		if ( !$this->extensionRegistry->isLoaded( 'CreateWiki' ) ||
			!$this->getConfig()->get( ConfigNames::EnableReopenWiki )
		) {
			throw new ErrorPageError( 'managewiki-unavailable', 'disabledspecialpage-disabled' );
		}
		if ( !$this->databaseUtils->isCurrentWikiCentral() ) {
			throw new ErrorPageError( 'managewiki-unavailable', 'managewiki-unavailable-notcentralwiki' );
		}

		$this->requireNamedUser();
		parent::execute( $par );
	}

	/** @inheritDoc */
	protected function getFormFields(): array {
		return [
			'dbname' => [
				'type' => 'text',
				'label-message' => 'managewiki-label-dbname',
				'required' => true,
			],
		];
	}

	/** @inheritDoc */
	protected function alterForm( HTMLForm $form ): void {
		$form->setSubmitTextMsg( 'managewiki-reopenwiki-submit' );
	}

	/** @inheritDoc */
	protected function getDisplayFormat(): string {
		return 'ooui';
	}

	/** @inheritDoc */
	public function onSubmit( array $data ): Status {
		if ( $this->getUser()->pingLimiter( 'reopenwiki' ) ) {
			return Status::newFatal( 'actionthrottledtext' );
		}

		return $this->wikiReopener->reopen( $data['dbname'], $this->getUser() );
	}

	/** @inheritDoc */
	public function onSuccess(): void {
		$this->getOutput()->addWikiMsg( 'managewiki-reopenwiki-success' );
	}

	/** @inheritDoc */
	public function getDescription(): Message {
		return $this->msg( 'managewiki-reopenwiki' );
	}

	/** @inheritDoc */
	public function doesWrites(): true {
		return true;
	}

	/** @inheritDoc */
	protected function getGroupName(): string {
		return 'wiki';
	}

	/** @inheritDoc */
	public function isListed(): bool {
		return $this->extensionRegistry->isLoaded( 'CreateWiki' ) &&
			$this->getConfig()->get( ConfigNames::EnableReopenWiki ) &&
			$this->databaseUtils->isCurrentWikiCentral();
	}
}
