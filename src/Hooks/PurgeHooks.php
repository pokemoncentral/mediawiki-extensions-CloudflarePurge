<?php
/**
 * This file is part of the CloudflarePurge extension for MediaWiki.
 *
 * @file
 * @license MIT
 */

declare( strict_types=1 );

namespace MediaWiki\Extension\CloudflarePurge\Hooks;

use File;
use JobQueueGroup;
use JobSpecification;
use ManualLogEntry;
use MediaWiki\Cache\HTMLCacheUpdater;
use MediaWiki\Config\Config;
use MediaWiki\Hook\FileDeleteCompleteHook;
use MediaWiki\Hook\FileUndeleteCompleteHook;
use MediaWiki\Hook\PageMoveCompleteHook;
use MediaWiki\Hook\UploadCompleteHook;
use MediaWiki\Page\Hook\ArticlePurgeHook;
use MediaWiki\Page\Hook\PageDeleteCompleteHook;
use MediaWiki\Page\Hook\PageUndeleteCompleteHook;
use MediaWiki\Page\PageReference;
use MediaWiki\Page\ProperPageIdentity;
use MediaWiki\Permissions\Authority;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Storage\Hook\PageSaveCompleteHook;
use MediaWiki\Title\Title;
use RepoGroup;

/**
 * Enqueues Cloudflare purge jobs for the entity that actually changed.
 *
 * Deliberately scoped to the changed entity only: we never traverse backlinks
 * or transclusions. A hot template can be embedded on thousands of pages, and
 * purging them all at once would trigger a revalidation stampede against the
 * app servers. Dependent pages instead expire naturally over the edge TTL +
 * stale-while-revalidate window. Media files are bucket-served with no fan-out,
 * so they are purged eagerly.
 */
class PurgeHooks implements
	PageSaveCompleteHook,
	PageMoveCompleteHook,
	PageDeleteCompleteHook,
	PageUndeleteCompleteHook,
	ArticlePurgeHook,
	UploadCompleteHook,
	FileDeleteCompleteHook,
	FileUndeleteCompleteHook
{

	public function __construct(
		private readonly Config $config,
		private readonly JobQueueGroup $jobQueueGroup,
		private readonly HTMLCacheUpdater $htmlCacheUpdater,
		private readonly RepoGroup $repoGroup
	) {
	}

	/**
	 * @inheritDoc
	 */
	public function onPageSaveComplete( $wikiPage, $user, $summary, $flags, $revisionRecord, $editResult ) {
		$this->enqueuePage( $wikiPage );
	}

	/**
	 * @inheritDoc
	 */
	public function onPageMoveComplete( $old, $new, $user, $pageid, $redirid, $reason, $revision ) {
		// Purge both the old title (now a redirect) and the new title.
		$this->enqueuePage( Title::newFromLinkTarget( $old ) );
		$this->enqueuePage( Title::newFromLinkTarget( $new ) );
	}

	/**
	 * @inheritDoc
	 */
	public function onPageDeleteComplete(
		ProperPageIdentity $page,
		Authority $deleter,
		string $reason,
		int $pageID,
		RevisionRecord $deletedRev,
		ManualLogEntry $logEntry,
		int $archivedRevisionCount
	) {
		// Replace the cached 200 with a 404 promptly.
		$this->enqueuePage( $page );
	}

	/**
	 * @inheritDoc
	 */
	public function onPageUndeleteComplete(
		ProperPageIdentity $page,
		Authority $restorer,
		string $reason,
		RevisionRecord $restoredRev,
		ManualLogEntry $logEntry,
		int $restoredRevisionCount,
		bool $created,
		array $restoredPageIds
	): void {
		$this->enqueuePage( $page );
	}

	/**
	 * @inheritDoc
	 */
	public function onArticlePurge( $wikiPage ) {
		// Manual action=purge: clear the edge too.
		$this->enqueuePage( $wikiPage );
		return true;
	}

	/**
	 * @inheritDoc
	 */
	public function onUploadComplete( $uploadBase ) {
		$file = $uploadBase->getLocalFile();
		if ( $file instanceof File ) {
			$this->enqueueFile( $file );
		}
	}

	/**
	 * @inheritDoc
	 */
	public function onFileDeleteComplete( $file, $oldimage, $article, $user, $reason ) {
		// $oldimage set means only one historical revision was deleted; the
		// live original and its thumbnails are unchanged, so skip the purge.
		if ( $oldimage ) {
			return;
		}
		if ( $file instanceof File ) {
			$this->enqueueFile( $file );
		}
	}

	/**
	 * @inheritDoc
	 */
	public function onFileUndeleteComplete( $title, $fileVersions, $user, $reason ) {
		$file = $this->repoGroup->getLocalRepo()->newFile( $title );
		if ( $file instanceof File && $file->exists() ) {
			// Covers the restored original, thumbnails and the File: page.
			$this->enqueueFile( $file );
		} elseif ( $title instanceof PageReference ) {
			// Only page revisions came back; purge the description page.
			$this->enqueuePage( $title );
		}
	}

	/**
	 * Enqueue a purge for a single page's own URLs (no fan-out).
	 *
	 * @param PageReference $page
	 */
	private function enqueuePage( PageReference $page ): void {
		if ( !$this->config->get( 'CloudflarePurgeEnabled' ) ) {
			return;
		}
		// PURGE_URLS_LINKSUPDATE_ONLY yields only the canonical page URL and
		// drops the action=history / action=raw index.php URLs: those carry
		// query strings a CDN typically does not cache, so purging them would
		// just waste Cloudflare API quota.
		$urls = $this->htmlCacheUpdater->getUrls( $page, HTMLCacheUpdater::PURGE_URLS_LINKSUPDATE_ONLY );
		if ( $urls === [] ) {
			return;
		}
		$this->push( [ 'htmlUrls' => array_values( $urls ) ] );
	}

	/**
	 * Enqueue a purge for a media file: original, thumbnail directory and the
	 * File: description page.
	 *
	 * @param File $file
	 */
	private function enqueueFile( File $file ): void {
		if ( !$this->config->get( 'CloudflarePurgeEnabled' ) ) {
			return;
		}
		$params = [];

		$url = $file->getUrl();
		if ( is_string( $url ) && $url !== '' ) {
			$params['files'] = [ $url ];
		}

		$thumbDir = $file->getThumbUrl( false );
		if ( is_string( $thumbDir ) && $thumbDir !== '' ) {
			$params['prefixes'] = [ $thumbDir ];
		}

		$title = $file->getTitle();
		if ( $title instanceof PageReference ) {
			$urls = $this->htmlCacheUpdater->getUrls( $title, HTMLCacheUpdater::PURGE_URLS_LINKSUPDATE_ONLY );
			if ( $urls !== [] ) {
				$params['htmlUrls'] = array_values( $urls );
			}
		}

		if ( $params === [] ) {
			return;
		}
		$this->push( $params );
	}

	/**
	 * Lazily enqueue a purge job (DB insert deferred to after the response,
	 * so the web request is never blocked).
	 *
	 * @param array<string,string[]> $params
	 */
	private function push( array $params ): void {
		$this->jobQueueGroup->lazyPush(
			new JobSpecification( 'cloudflarePurge', $params, [ 'removeDuplicates' => true ] )
		);
	}
}
