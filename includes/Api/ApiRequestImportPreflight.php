<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Api;

use MediaWiki\Api\ApiBase;
use MediaWiki\Api\ApiMain;
use MediaWiki\Api\ApiResult;
use Miraheze\RequestImport\Remote\PreflightChecker;
use Miraheze\RequestImport\Remote\RemoteCredentials;
use Wikimedia\ParamValidator\ParamValidator;

class ApiRequestImportPreflight extends ApiBase {

	public function __construct(
		ApiMain $mainModule,
		string $moduleName,
		private readonly PreflightChecker $preflightChecker,
	) {
		parent::__construct( $mainModule, $moduleName );
	}

	public function execute(): void {
		$this->checkUserRightsAny( 'request-import' );

		// Every call makes requests to a wiki that is not ours, so a limit is needed to not be used against it.
		if ( $this->getUser()->pingLimiter( 'requestimport-preflight' ) ) {
			$this->dieWithError( 'apierror-ratelimited' );
		}

		$params = $this->extractRequestParams();
		$result = $this->preflightChecker->check(
			$params['url'],
			$params['target'],
			$this->getUser()->getName(),
			RemoteCredentials::fromInput( $params['username'], $params['password'] )
		);

		$problems = [];
		foreach ( $result->problems as $problem ) {
			$problems[] = [
				'kind' => $problem->kind->value,
				'message' => $this->msg( $problem->kind->getMessageKey(), ...$problem->params )->text(),
			];
		}

		ApiResult::setIndexedTagName( $problems, 'problem' );

		$output = [
			'ok' => $result->isOK(),
			'problems' => $problems,
		];

		$info = $result->info;
		if ( $info !== null ) {
			$output['wiki'] = [
				'apiurl' => $info->apiUrl,
				'sitename' => $info->siteName,
				'generator' => $info->generator,
				'language' => $info->language,
				'license' => [ 'text' => $info->rightsText, 'url' => $info->rightsUrl ],
				'pages' => $info->pages,
				'revisions' => $info->revisions,
				'files' => $info->files,
			];
		}

		$this->getResult()->addValue( null, $this->getModuleName(), $output );
	}

	/** @inheritDoc */
	public function getAllowedParams(): array {
		return [
			'password' => [
				ParamValidator::PARAM_TYPE => 'string',
				ParamValidator::PARAM_DEFAULT => '',
				ParamValidator::PARAM_SENSITIVE => true,
			],
			'target' => [
				ParamValidator::PARAM_TYPE => 'string',
				ParamValidator::PARAM_REQUIRED => true,
			],
			'url' => [
				ParamValidator::PARAM_TYPE => 'string',
				ParamValidator::PARAM_REQUIRED => true,
			],
			'username' => [
				ParamValidator::PARAM_TYPE => 'string',
				ParamValidator::PARAM_DEFAULT => '',
			],
		];
	}

	/** @inheritDoc */
	public function mustBePosted(): true {
		return true;
	}

	/** @inheritDoc */
	public function needsToken(): string {
		return 'csrf';
	}

	/** @inheritDoc */
	public function isInternal(): true {
		return true;
	}
}
