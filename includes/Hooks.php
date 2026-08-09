<?php

namespace MediaWiki\Extension\Score;

use MediaWiki\Config\Config;
use MediaWiki\Parser\Hook\ParserFirstCallInitHook;
use MediaWiki\Specials\Hook\SoftwareInfoHook;

class Hooks implements
	ParserFirstCallInitHook,
	SoftwareInfoHook
{
	public function __construct(
		private readonly Config $config,
	) {
	}

	/** @inheritDoc */
	public function onParserFirstCallInit( $parser ) {
		$parser->setHook( 'score', Score::render( ... ) );
	}

	/** @inheritDoc */
	public function onSoftwareInfo( &$software ) {
		try {
			$software[ '[https://lilypond.org/ LilyPond]' ] = Score::getLilypondVersion();
		} catch ( ScoreException ) {
			// LilyPond executable can't found
		}
	}

}
