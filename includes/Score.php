<?php
/*
	Score, a MediaWiki extension for rendering musical scores with LilyPond.
	Copyright © 2011 Alexander Klauer

	This program is free software: you can redistribute it and/or modify
	it under the terms of the GNU General Public License as published by
	the Free Software Foundation, either version 3 of the License, or
	(at your option) any later version.

	This program is distributed in the hope that it will be useful,
	but WITHOUT ANY WARRANTY; without even the implied warranty of
	MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
	GNU General Public License for more details.

	You should have received a copy of the GNU General Public License
	along with this program.  If not, see <http://www.gnu.org/licenses/>.

	To contact the author:
	<Graf.Zahl@gmx.net>
	http://en.wikisource.org/wiki/User_talk:GrafZahl
	https://github.com/TheCount/score

 */

namespace MediaWiki\Extension\Score;

use Exception;
use MediaWiki\Html\Html;
use MediaWiki\Json\FormatJson;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\Media\InvalidSVGException;
use MediaWiki\Media\SVGReader;
use MediaWiki\MediaWikiServices;
use MediaWiki\Message\Message;
use MediaWiki\Output\StreamFile;
use MediaWiki\Parser\Parser;
use MediaWiki\Parser\PPFrame;
use MediaWiki\Status\Status;
use MediaWiki\Title\Title;
use MediaWiki\WikiMap\WikiMap;
use Shellbox\Command\BoxedCommand;
use Wikimedia\FileBackend\FileBackend;
use Wikimedia\FileBackend\FSFileBackend;
use Wikimedia\LockManager\NullLockManager;
use Wikimedia\Mime\XmlTypeCheck;
use Wikimedia\ScopedCallback;

/**
 * Score class.
 */
class Score {
	/**
	 * Version for cache invalidation.
	 */
	private const int CACHE_VERSION = 1;

	/**
	 * Cache expiry time for the LilyPond version
	 */
	private const int VERSION_TTL = 3600;

	/**
	 * Supported score languages.
	 */
	private const array SUPPORTED_LANGS = [ 'lilypond', 'ABC' ];

	/**
	 * Supported note languages.
	 * Key is LilyPond filename. Value is language code
	 */
	public const array SUPPORTED_NOTE_LANGUAGES = [
		'arabic' => 'ar',
		'catalan' => 'ca',
		'deutsch' => 'de',
		'english' => 'en',
		'espanol' => 'es',
		'italiano' => 'it',
		'nederlands' => 'nl',
		'norsk' => 'no',
		'portugues' => 'pt',
		'suomi' => 'fi',
		'svenska' => 'sv',
		'vlaams' => 'vls',
	];

	/**
	 * Default language used for notes.
	 */
	private const string DEFAULT_NOTE_LANGUAGE = 'nederlands';

	/**
	 * LilyPond version string.
	 * It defaults to null and is set the first time it is required.
	 */
	private static ?string $lilypondVersion = null;

	private static ?FileBackend $backend = null;

	/**
	 * Throws proper ScoreException in case of failed shell executions.
	 *
	 * @param string $message Message key to display
	 * @param array $params Message parameters
	 * @param string $output collected output from stderr.
	 * @param string|bool $factoryDir The factory directory to replace with "..."
	 *
	 * @throws ScoreException always.
	 */
	private static function throwCallException( $message, array $params, $output, $factoryDir = false ): never {
		/* clean up the output a bit */
		if ( $factoryDir ) {
			$output = str_replace( $factoryDir, '...', $output );
		}
		$params[] = Html::rawElement( 'pre',
			// Error messages from LilyPond & abc2ly are always English
			[ 'lang' => 'en', 'dir' => 'ltr' ],
			htmlspecialchars( $output )
		);
		throw new ScoreException( $message, $params );
	}

	/**
	 * @throws ScoreException if LilyPond could not be executed properly.
	 */
	public static function getLilypondVersion(): string {
		global $wgScoreLilyPondFakeVersion;

		if ( strlen( $wgScoreLilyPondFakeVersion ) ) {
			return $wgScoreLilyPondFakeVersion;
		}
		if ( self::$lilypondVersion === null ) {
			// In case fetchLilypondVersion() throws an exception
			self::$lilypondVersion = 'disabled';

			$cache = MediaWikiServices::getInstance()->getLocalServerObjectCache();
			self::$lilypondVersion = $cache->getWithSetCallback(
				$cache->makeGlobalKey( __CLASS__, 'lilypond-version' ),
				self::VERSION_TTL,
				function () {
					return self::fetchLilypondVersion();
				}
			);
		}

		return self::$lilypondVersion;
	}

	/**
	 * Determines the version of LilyPond in use without caching
	 *
	 * @throws ScoreException if LilyPond could not be executed properly.
	 */
	private static function fetchLilypondVersion(): string {
		global $wgScoreLilyPond, $wgScoreEnvironment;

		$result = self::boxedCommand()
			->routeName( 'score-lilypond' )
			->params( $wgScoreLilyPond, '--version' )
			->environment( $wgScoreEnvironment )
			->includeStderr()
			->execute();

		$output = $result->getStdout();
		if ( $result->getExitCode() != 0 ) {
			self::throwCallException( 'score-versionerr', [], $output );
		}

		if ( !preg_match( '/^GNU LilyPond (\S+)/', $output, $m ) ) {
			self::throwCallException( 'score-versionerr', [], $output );
		}
		return $m[1];
	}

	/**
	 * Return a BoxedCommand object, or throw an exception if shell execution is
	 * disabled.
	 *
	 * The check for $wgScoreDisableExec should be redundant with checks in the
	 * callers, since the callers generally need to avoid writing input files.
	 * We check twice to be safe.
	 *
	 * @throws ScoreDisabledException
	 */
	private static function boxedCommand(): BoxedCommand {
		global $wgScoreDisableExec;

		if ( $wgScoreDisableExec ) {
			throw new ScoreDisabledException();
		}

		return MediaWikiServices::getInstance()->getShellCommandFactory()
			->createBoxed( 'score' )
			->disableNetwork()
			->firejailDefaultSeccomp();
	}

	/**
	 * Creates the specified local directory if it does not exist yet.
	 * Otherwise does nothing.
	 *
	 * @param string $path Local path to directory to be created.
	 * @param int|null $mode Chmod value of the new directory.
	 *
	 * @throws ScoreException if the directory does not exist and could not
	 * 	be created.
	 */
	private static function createDirectory( string $path, ?int $mode = null ) {
		if ( !is_dir( $path ) ) {
			$rc = wfMkdirParents( $path, $mode, __METHOD__ );
			if ( !$rc ) {
				throw new ScoreException( 'score-nooutput', [ $path ] );
			}
		}
	}

	private static function getBaseUrl(): bool|string {
		global $wgScorePath, $wgUploadPath;
		if ( $wgScorePath === false ) {
			return "{$wgUploadPath}/lilypond";
		}

		return $wgScorePath;
	}

	public static function getBackend(): FileBackend {
		global $wgScoreFileBackend;

		if ( $wgScoreFileBackend ) {
			return MediaWikiServices::getInstance()->getFileBackendGroup()
				->get( $wgScoreFileBackend );
		}

		if ( !self::$backend ) {
			global $wgScoreDirectory, $wgUploadDirectory;
			if ( $wgScoreDirectory === false ) {
				$dir = "{$wgUploadDirectory}/lilypond";
			} else {
				$dir = $wgScoreDirectory;
			}
			self::$backend = new FSFileBackend( [
				'name' => 'score-backend',
				'wikiId' => WikiMap::getCurrentWikiId(),
				'lockManager' => new NullLockManager( [] ),
				'containerPaths' => [ 'score-render' => $dir ],
				'fileMode' => 0777,
				'obResetFunc' => wfResetOutputBuffers( ... ),
				'streamMimeFunc' => StreamFile::contentTypeFromPath( ... ),
				'statusWrapper' => Status::wrap( ... ),
				'logger' => LoggerFactory::getInstance( 'score' ),
			] );
		}

		return self::$backend;
	}

	/**
	 * Callback for Parser's hook on 'score' tags. Renders the score code.
	 *
	 * @param string|null $code Score code.
	 * @param array $args Array of score tag attributes.
	 * @param Parser $parser
	 * @param PPFrame $frame Expansion frame, not used by this extension.
	 *
	 * @throws ScoreException
	 * @return string Image link HTML, and possibly anchor to MIDI file.
	 */
	public static function render( $code, array $args, Parser $parser, PPFrame $frame ) {
		return self::renderScore( $code, $args, $parser );
	}

	/**
	 * Renders the score code (LilyPond, ABC, etc.) in a <score>…</score> tag.
	 *
	 * @param string|null $code Score code.
	 * @param array $args Array of score tag attributes.
	 * @param Parser|null $parser Parser must be set when called during a wiki page parse.
	 *
	 * @throws ScoreException
	 * @return string Image link HTML, and possibly anchor to MIDI file.
	 */
	public static function renderScore( $code, array $args, ?Parser $parser = null ) {
		global $wgTmpDirectory;

		// T388821
		if ( $code === null ) {
			return '';
		}

		try {
			$baseUrl = self::getBaseUrl();
			$baseStoragePath = self::getBackend()->getRootStoragePath() . '/score-render';

			// options to self::generateHTML()
			$options = [];

			if ( isset( $args['line_width_inches'] ) ) {
				$lineWidthInches = abs( (float)$args[ 'line_width_inches' ] );
				if ( $lineWidthInches > 0 ) {
					$options['line_width_inches'] = $lineWidthInches;
				}
			}

			/* temporary working directory to use */
			$fuzz = md5( (string)mt_rand() );
			$options['factory_directory'] = $wgTmpDirectory . "/MWLP.$fuzz";

			/* Score language selection */
			if ( array_key_exists( 'lang', $args ) ) {
				$options['lang'] = $args['lang'];
			} else {
				$options['lang'] = 'lilypond';
			}
			if ( !in_array( $options['lang'], self::SUPPORTED_LANGS, true ) ) {
				throw new ScoreException( 'score-invalidlang',
					[ htmlspecialchars( $options['lang'] ) ] );
			}

			/* Override MIDI file? */
			if ( array_key_exists( 'override_midi', $args ) ) {
				$file = MediaWikiServices::getInstance()->getRepoGroup()
					->findFile( $args['override_midi'] );
				if ( $file === false ) {
					throw new ScoreException( 'score-midioverridenotfound',
						[ htmlspecialchars( $args['override_midi'] ) ] );
				}
				if ( $parser ) {
					$parser->getOutput()->addImage( $file->getName() );
				}

				$options['override_midi'] = true;
				$options['midi_file'] = $file;
				/* Set output stuff in case audio rendering is requested */
				$sha1 = $file->getSha1();
				$audioRelDir = "override-midi/{$sha1[0]}/{$sha1[1]}";
				$audioRel = "$audioRelDir/$sha1.mp3";
				$options['audio_storage_dir'] = "$baseStoragePath/$audioRelDir";
				$options['audio_storage_path'] = "$baseStoragePath/$audioRel";
				$options['audio_url'] = "$baseUrl/$audioRel";
				$options['audio_sha_name'] = "$sha1.mp3";
				if ( $parser ) {
					$parser->addTrackingCategory( 'score-deprecated-category' );
				}
			} else {
				$options['override_midi'] = false;
			}

			// Raw rendering?
			$options['raw'] = array_key_exists( 'raw', $args );

			/* Note language selection */
			if ( array_key_exists( 'note-language', $args ) ) {
				if ( !$options['raw'] ) {
					$options['note-language'] = $args['note-language'];
				} else {
					throw new ScoreException( 'score-notelanguagewithraw' );
				}
			} else {
				$options['note-language'] = self::DEFAULT_NOTE_LANGUAGE;
			}
			if ( !isset( self::SUPPORTED_NOTE_LANGUAGES[$options['note-language']] ) ) {
				throw new ScoreException(
					'score-invalidnotelanguage', [
						Message::plaintextParam( $options['note-language'] ),
						Message::plaintextParam( implode( ', ', array_keys( self::SUPPORTED_NOTE_LANGUAGES ) ) )
					]
				);
			}

			/* Override audio file? */
			if ( array_key_exists( 'override_audio', $args )
				|| array_key_exists( 'override_ogg', $args ) ) {
				$overrideAudio = $args['override_ogg'] ?? $args['override_audio'];
				$t = Title::newFromText( $overrideAudio, NS_FILE );
				if ( $t === null ) {
					throw new ScoreException( 'score-invalidaudiooverride',
						[ htmlspecialchars( $overrideAudio ) ] );
				}
				if ( !$t->isKnown() ) {
					throw new ScoreException( 'score-audiooverridenotfound',
						[ htmlspecialchars( $overrideAudio ) ] );
				}
				$options['override_audio'] = true;
				$options['audio_name'] = $overrideAudio;
				if ( $parser ) {
					$parser->addTrackingCategory( 'score-deprecated-category' );
				}
			} else {
				$options['override_audio'] = false;
			}

			/* Audio rendering? */
			$options['generate_audio'] = array_key_exists( 'sound', $args )
				|| array_key_exists( 'vorbis', $args );

			if ( $options['generate_audio'] && $options['override_audio'] ) {
				throw new ScoreException( 'score-convertoverrideaudio' );
			}

			// Input for cache key
			$cacheOptions = [
				'code' => $code,
				'lang' => $options['lang'],
				'note-language' => $options['note-language'],
				'raw' => $options['raw'],
				'ExtVersion' => self::CACHE_VERSION,
				'LyVersion' => self::getLilypondVersion(),
			];

			/* image file path and URL prefixes */
			$imageCacheName = \Wikimedia\base_convert( sha1( serialize( $cacheOptions ) ), 16, 36, 31 );
			$imagePrefixEnd = "{$imageCacheName[0]}/" .
				"{$imageCacheName[1]}/$imageCacheName";
			$options['dest_storage_path'] = "$baseStoragePath/$imagePrefixEnd";
			$options['dest_url'] = "$baseUrl/$imagePrefixEnd";
			$options['file_name_prefix'] = substr( $imageCacheName, 0, 8 );

			$html = self::generateHTML( $parser, $code, $options );
		} catch ( ScoreException $e ) {
			if ( $parser ) {
				if ( $e->isTracked() ) {
					$parser->addTrackingCategory( 'score-error-category' );
				}
			}
			$html = $e->getHtml();
		}

		// Mark the page as using the score extension, it makes easier
		// to track all those pages.
		$parser?->addTrackingCategory( 'score-use-category' );

		return $html;
	}

	/**
	 * Generates the HTML code for a score tag.
	 *
	 * @param Parser|null $parser MediaWiki parser, provide when inside parse of wiki page
	 * @param string $code Score code.
	 * @param array $options array of rendering options.
	 * 	The options keys are:
	 * 	- factory_directory: string Path to directory in which files
	 * 		may be generated without stepping on someone else's
	 * 		toes. The directory may not exist yet. Required.
	 * 	- generate_audio: bool Whether to create an audio file in
	 * 		TimedMediaHandler. If set to true, the override_audio option
	 * 		must be set to false. Required.
	 *  - dest_storage_path: The path of the destination directory relative to
	 *  	the current backend. Required.
	 *  - dest_url: The default destination URL. Required.
	 *  - file_name_prefix: The filename prefix used for all files
	 *  	in the default destination directory. Required.
	 * 	- lang: string Score language. Required.
	 * 	- override_midi: bool Whether to use a user-provided MIDI file.
	 * 		Required.
	 * 	- midi_file: If override_midi is true, MIDI file object.
	 * 	- audio_storage_dir: If override_midi and generate_audio are true, the
	 * 		backend directory in which the audio file is to be stored.
	 * 	- audio_storage_path: string If override_midi and generate_audio are true,
	 * 		the backend path at which the generated audio file is to be
	 * 		stored.
	 * 	- audio_url: string If override_midi and generate_audio is true,
	 * 		the URL corresponding to audio_storage_path
	 *  - audio_sha_name: string If override_midi, generated audio file name.
	 * 	- override_audio: bool Whether to generate a wikilink to a
	 * 		user-provided audio file. If set to true, the sound
	 * 		option must be set to false. Required.
	 * 	- audio_name: string If override_audio is true, the audio file name
	 * 	- raw: bool Whether to assume raw LilyPond code. Ignored if the
	 * 		language is not lilypond, required otherwise.
	 *	- note-language: language to use for notes (one of supported by LilyPond)
	 *
	 * @return string HTML.
	 *
	 * @throws Exception
	 * @throws ScoreException if an error occurs.
	 */
	private static function generateHTML( ?Parser $parser, $code, $options ) {
		global $wgScoreOfferSourceDownload;

		$cleanup = new ScopedCallback( function () use ( $options ) {
			self::eraseDirectory( $options['factory_directory'] );
		} );
		if ( $parser ) {
			$parser->getOutput()->addModuleStyles( [ 'ext.score.styles' ] );
			$parser->getOutput()->addModules( [ 'ext.score.popup' ] );
		}

		$backend = self::getBackend();
		$fileIter = $backend->getFileList(
			[ 'dir' => $options['dest_storage_path'], 'topOnly' => true ] );
		if ( $fileIter === null ) {
			throw new ScoreException( 'score-file-list-error' );
		}
		$existingFiles = [];
		foreach ( $fileIter as $file ) {
			$existingFiles[$file] = true;
		}

		/* Generate SVG and MIDI files if necessary */
		$imageFileName = "{$options['file_name_prefix']}.svg";
		$multi1FileName = "{$options['file_name_prefix']}-1.svg";
		$midiFileName = "{$options['file_name_prefix']}.midi";
		$metaDataFileName = "{$options['file_name_prefix']}.json";
		$audioUrl = '';

		if ( isset( $existingFiles[$metaDataFileName] ) ) {
			$metaDataFile = $backend->getFileContents(
				[ 'src' => "{$options['dest_storage_path']}/$metaDataFileName" ] );
			if ( $metaDataFile === false ) {
				throw new ScoreException( 'score-nocontent', [ $metaDataFileName ] );
			}
			$metaData = FormatJson::decode( $metaDataFile, true );
		} else {
			$metaData = [];
		}

		// Renders from before SVG-only output (T438258) have their sizes in the
		// metadata under the PNG names. Show the stored PNG files for those rather
		// than rendering again, which fails while rendering is disabled.
		$usePng = false;
		if (
			!isset( $metaData[$imageFileName]['size'] )
			&& !isset( $metaData[$multi1FileName]['size'] )
		) {
			$pngFileName = "{$options['file_name_prefix']}.png";
			$pngMulti1FileName = "{$options['file_name_prefix']}-page1.png";
			if (
				( isset( $existingFiles[$pngFileName] ) && isset( $metaData[$pngFileName]['size'] ) )
				|| ( isset( $existingFiles[$pngMulti1FileName] ) && isset( $metaData[$pngMulti1FileName]['size'] ) )
			) {
				$usePng = true;
				$imageFileName = $pngFileName;
				$multi1FileName = $pngMulti1FileName;
			}
		}

		if (
			!isset( $existingFiles[$metaDataFileName] )
			|| (
				!isset( $existingFiles[$imageFileName] )
				&& !isset( $existingFiles[$multi1FileName] )
			)
			|| (
				!isset( $metaData[$imageFileName]['size'] )
				&& !isset( $metaData[$multi1FileName]['size'] )
			)
			|| !isset( $existingFiles[$midiFileName] ) ) {
			$existingFiles += self::generateSvgAndMidi( $code, $options, $metaData );
		}

		/* Generate audio file if necessary */
		if ( $options['generate_audio'] ) {
			$audioFileName = "{$options['file_name_prefix']}.mp3";
			if ( $options['override_midi'] ) {
				$audioUrl = $options['audio_url'];
				$audioPath = $options['audio_storage_path'];
				$exists = $backend->fileExists( [ 'src' => $options['audio_storage_path'] ] );
				if (
					!$exists ||
					!isset( $metaData[ $options['audio_sha_name'] ]['length'] ) ||
					!$metaData[ $options['audio_sha_name'] ]['length']
				) {
					$backend->prepare( [ 'dir' => $options['audio_storage_dir'] ] );
					$sourcePath = $options['midi_file']->getLocalRefPath();
					self::generateAudio( $sourcePath, $options, $audioPath, $metaData );
				}
			} else {
				$audioUrl = "{$options['dest_url']}/$audioFileName";
				$audioPath = "{$options['dest_storage_path']}/$audioFileName";
				if (
					!isset( $existingFiles[$audioFileName] ) ||
					!isset( $metaData[$audioFileName]['length'] ) ||
					!$metaData[$audioFileName]['length']
				) {
					// Maybe we just generated it
					$sourcePath = "{$options['factory_directory']}/file.midi";
					if ( !file_exists( $sourcePath ) ) {
						// No, need to fetch it from the backend
						$sourceFileRef = $backend->getLocalReference(
							[ 'src' => "{$options['dest_storage_path']}/$midiFileName" ] );
						if ( !$sourceFileRef ) {
							throw new ScoreException( 'score-audioconversionerr', [ $sourcePath ] );
						}
						$sourcePath = $sourceFileRef->getPath();
					}
					self::generateAudio( $sourcePath, $options, $audioPath, $metaData );
				}
			}
		}

		/* return output link(s) */
		if ( isset( $existingFiles[$imageFileName] ) ) {
			[ $width, $height ] = $metaData[$imageFileName]['size'];
			$alt = wfMessage( 'score-img-alt' )
				->inContentLanguage()
				->plain();
			$attribs = [
				'src' => "{$options['dest_url']}/$imageFileName",
				'width' => $width,
				'height' => $height,
				'alt' => $alt,
			];
			$link = Html::rawElement( 'img', $attribs );
		} elseif ( isset( $existingFiles[$multi1FileName] ) ) {
			$link = '';
			for ( $i = 1; ; ++$i ) {
				$fileName = $usePng
					? "{$options['file_name_prefix']}-page$i.png"
					: "{$options['file_name_prefix']}-$i.svg";
				if ( !isset( $existingFiles[$fileName] ) ) {
					break;
				}
				$pageNumb = wfMessage( 'score-page' )
					->inContentLanguage()
					->numParams( $i )
					->plain();
				$pageAlt = wfMessage( 'score-img-alt-page' )
					->inContentLanguage()
					->numParams( $i )
					->plain();
				[ $width, $height ] = $metaData[$fileName]['size'];
				$attribs = [
					'src' => "{$options['dest_url']}/$fileName",
					'width' => $width,
					'height' => $height,
					'alt' => $pageAlt,
					'title' => $pageNumb,
					'style' => "margin-bottom:1em"
				];
				$link .= Html::rawElement( 'img', $attribs );
			}
		} else {
			$link = '';
		}
		if ( $options['generate_audio'] ) {
			$link .= '<div style="margin-top: 3px;">' .
				Html::rawElement(
					'audio',
					[
						'controls' => true
					],
					Html::openElement(
						'source',
						[
							'src' => $audioUrl,
							'type' => 'audio/mpeg',
						]
					) .
					"<div>" .
					wfMessage( 'score-audio-fallback' )
						->params(
							(string)MediaWikiServices::getInstance()->getUrlUtils()
								->expand( $audioUrl, PROTO_CURRENT )
						)
						->parse() .
					'</div>'
				) .
				'</div>';
		}
		if ( $parser && $options['override_audio'] !== false ) {
			$link .= $parser->recursiveTagParse( "[[File:{$options['audio_name']}]]" );
		}

		// Clean up the factory directory now
		ScopedCallback::consume( $cleanup );

		$attributes = [
			'class' => 'mw-ext-score noresize'
		];

		if ( $usePng ) {
			$attributes['class'] .= ' mw-ext-score-png';
		} else {
			// support SVG dark mode output using "skin-invert" CSS class, T431148
			$attributes['class'] .= ' mw-ext-score-svg skin-invert';
		}

		if ( $options['override_midi']
			|| isset( $existingFiles["{$options['file_name_prefix']}.midi"] ) ) {
			$attributes['data-mw-midi'] = $options['override_midi'] ?
				$options['midi_file']->getUrl()
				: "{$options['dest_url']}/{$options['file_name_prefix']}.midi";
		}

		if ( $wgScoreOfferSourceDownload
			&& isset( $existingFiles["{$options['file_name_prefix']}.ly"] )
		) {
			$attributes['data-mw-source'] = "{$options['dest_url']}/{$options['file_name_prefix']}.ly";
		}

		// Wrap score in div container.
		return Html::rawElement( 'div', $attributes, $link );
	}

	/**
	 * Generates score SVG file(s) and a MIDI file. Stores lilypond file.
	 *
	 * @param string $code Score code.
	 * @param array $options Rendering options. They are the same as for
	 * 	Score::generateHTML().
	 * @param array &$metaData array to hold information about images
	 *
	 * @return array of file names placed in the remote dest dir, with the
	 * 	file names in each key.
	 *
	 * @throws ScoreException on error.
	 */
	private static function generateSvgAndMidi( $code, $options, &$metaData ) {
		global $wgScoreLilyPond, $wgScoreDisableExec, $wgScoreAbc2Ly,
			$wgShellboxShell, $wgPhpCli, $wgScoreEnvironment;

		if ( $wgScoreDisableExec ) {
			throw new ScoreDisabledException();
		}

		/* Create the working environment */
		$factoryDirectory = $options['factory_directory'];
		self::createDirectory( $factoryDirectory, 0700 );
		$factoryMidi = "$factoryDirectory/file.midi";

		$command = self::boxedCommand()
			->routeName( 'score-lilypond' )
			->params(
				$wgShellboxShell,
				'scripts/generateSvgAndMidi.sh' )
			->outputFileToFile( 'file.midi', $factoryMidi )
			->outputGlobToFile( 'file', 'svg', $factoryDirectory )
			->includeStderr()
			->environment( [
				'SCORE_ABC2LY' => $wgScoreAbc2Ly,
				'SCORE_LILYPOND' => $wgScoreLilyPond,
				'SCORE_PHP' => $wgPhpCli
			] + $wgScoreEnvironment );
		self::addScript( $command, 'generateSvgAndMidi.sh' );
		if ( $options['lang'] === 'lilypond' ) {
			if ( $options['raw'] ) {
				$lilypondCode = $code;
			} else {
				$paperConfig = [];
				if ( isset( $options['line_width_inches'] ) ) {
					$paperConfig['line-width'] = $options['line_width_inches'] . "\in";
				}
				$paperCode = self::getPaperCode( $paperConfig );

				$lilypondCode = self::embedLilypondCode( $code, $options['note-language'], $paperCode );
			}
			$command->inputFileFromString( 'file.ly', $lilypondCode );
		} else {
			self::addScript( $command, 'removeTagline.php' );
			$command->inputFileFromString( 'file.abc', $code );
			$command->outputFileToString( 'file.ly' );
			$lilypondCode = '';
		}
		$result = $command->execute();

		if ( $result->getExitCode() != 0 ) {
			self::throwCompileException( $result->getStdout(), $options );
		}

		if ( $result->wasReceived( 'file.ly' ) ) {
			$lilypondCode = $result->getFileContents( 'file.ly' );
		}

		$numPages = 0;
		for ( $i = 1; ; $i++ ) {
			if ( !$result->wasReceived( "file-$i.svg" ) ) {
				$numPages = $i - 1;
				break;
			}
		}

		# LilyPond 2.24+ generates file.svg if there is only one page
		if ( $result->wasReceived( 'file.svg' ) ) {
			$numPages = 1;
		}

		if ( $numPages === 0 ) {
			throw new ScoreException( 'score-noimages' );
		}

		$needMidi = false;
		$haveMidi = $result->wasReceived( 'file.midi' );
		if ( !$options['raw'] || ( $options['generate_audio'] && !$options['override_midi'] ) ) {
			$needMidi = true;
			if ( !$haveMidi ) {
				throw new ScoreException( 'score-nomidi' );
			}
		}

		// Create the destination directory if it doesn't exist
		$backend = self::getBackend();
		$status = $backend->prepare( [ 'dir' => $options['dest_storage_path'] ] );
		if ( !$status->isOK() ) {
			throw new ScoreBackendException( $status );
		}

		// File names of generated files
		$newFiles = [];
		// Backend operation batch
		$ops = [];

		// Add LY source to its file
		$ops[] = [
			'op' => 'create',
			'content' => $lilypondCode,
			'dst' => "{$options['dest_storage_path']}/{$options['file_name_prefix']}.ly",
			'headers' => [
				'Content-Type' => 'text/x-lilypond; charset=utf-8'
			]
		];
		$newFiles["{$options['file_name_prefix']}.ly"] = true;

		if ( $needMidi ) {
			// Add the MIDI file to the batch
			$ops[] = [
				'op' => 'store',
				'src' => $factoryMidi,
				'dst' => "{$options['dest_storage_path']}/{$options['file_name_prefix']}.midi" ];
			$newFiles["{$options['file_name_prefix']}.midi"] = true;
			if ( !$status->isOK() ) {
				throw new ScoreBackendException( $status );
			}
		}

		// Add the SVG image files
		for ( $i = 1; $i <= $numPages; ++$i ) {
			$src = "$factoryDirectory/file-$i.svg";
			$dstFileName = "{$options['file_name_prefix']}-$i.svg";
			if ( $numPages === 1 ) {
				$src = "$factoryDirectory/file.svg";
				$dstFileName = "{$options['file_name_prefix']}.svg";
			}
			[ $width, $height ] = self::imageSize( $src );
			$metaData[$dstFileName]['size'] = [ $width, $height ];
			$newFiles[$dstFileName] = true;

			self::assertSvgIsSafe( $src );
			$dest = "{$options['dest_storage_path']}/$dstFileName";
			$ops[] = [
				'op' => 'store',
				'src' => $src,
				'dst' => $dest,
				'headers' => [
					'Content-Type' => 'image/svg+xml'
				]
			];
		}

		$dstFileName = "{$options['file_name_prefix']}.json";
		$dest = "{$options['dest_storage_path']}/$dstFileName";
		$ops[] = [
			'op' => 'create',
			'content' => FormatJson::encode( $metaData ),
			'dst' => $dest ];

		$newFiles[$dstFileName] = true;

		// Execute the batch
		$status = $backend->doQuickOperations( $ops );
		if ( !$status->isOK() ) {
			throw new ScoreBackendException( $status );
		}
		return $newFiles;
	}

	/**
	 * Reject a generated SVG that carries script or other active content before it
	 * is stored to the publicly served file backend.
	 *
	 * LilyPond only emits static drawing markup, so a script element, event-handler
	 * attribute, javascript: link or active-content element means the output was
	 * tampered with (the render runs user-controlled code). Fail closed instead of
	 * serving it from upload.wikimedia.org.
	 *
	 * @param string $svgPath Local path of the generated SVG
	 * @throws ScoreException if the SVG is not well-formed or carries disallowed content
	 */
	private static function assertSvgIsSafe( string $svgPath ): void {
		$check = new XmlTypeCheck( $svgPath, [ self::class, 'svgDisallowedContentFilter' ] );
		if ( !$check->wellFormed || $check->filterMatch ) {
			// Reuse the existing storage-step error; the file is not written to its
			// final location because it is unsafe.
			throw new ScoreException( 'score-backend-error',
				[ 'the generated SVG contained disallowed content' ] );
		}
	}

	/**
	 * XmlTypeCheck filter: return true when an element or attribute can carry script
	 * or active content. Public only so XmlTypeCheck can invoke it.
	 *
	 * @param string $name Element name, as "<namespaceURI>:<localName>" when namespaced
	 * @param array $attribs Attribute name => value map
	 * @param string|null $data Element text content (unused)
	 * @return bool True to reject the file
	 */
	public static function svgDisallowedContentFilter( string $name, array $attribs, $data = null ): bool {
		static $disallowedElements = [
			'script', 'foreignobject', 'iframe', 'handler', 'audio', 'video', 'embed', 'object',
		];
		if ( in_array( self::svgLocalName( $name ), $disallowedElements, true ) ) {
			return true;
		}
		foreach ( $attribs as $attrName => $attrValue ) {
			$attrLocal = self::svgLocalName( $attrName );
			// Event-handler attributes (onload, onclick, ...).
			if ( str_starts_with( $attrLocal, 'on' ) ) {
				return true;
			}
			// javascript: targets in href / xlink:href, ignoring whitespace obfuscation.
			if ( $attrLocal === 'href'
				&& str_starts_with( strtolower( preg_replace( '/\s+/', '', (string)$attrValue ) ), 'javascript:' )
			) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Lowercased local part of an element or attribute name that XmlTypeCheck passes
	 * as "<namespaceURI>:<localName>" (or bare when not namespaced).
	 *
	 * @param string $name
	 * @return string
	 */
	private static function svgLocalName( string $name ): string {
		return strtolower( substr( strrchr( ':' . $name, ':' ), 1 ) );
	}

	/**
	 * Add an input file from the scripts directory
	 */
	private static function addScript( BoxedCommand $command, string $script ): void {
		$command->inputFileFromFile( "scripts/$script",
			__DIR__ . "/../scripts/$script" );
	}

	/**
	 * Get error information from the output returned by scripts/generateSvgAndMidi.sh
	 * and throw a relevant error.
	 *
	 * @throws ScoreException
	 */
	private static function throwCompileException( string $stdout, array $options ): never {
		global $wgScoreDebugOutput;

		$message = self::extractMessage( $stdout );
		if ( !$message ) {
			$message = [ 'score-compilererr', [] ];
		} elseif ( !$wgScoreDebugOutput && $message[0] === 'score-compilererr' ) {
			// when input is not raw, we build the final lilypond file content
			// in self::embedLilypondCode. The user input then is not inserted
			// on the first line in the file we pass to lilypond and so we need
			// to offset error messages back.
			$scoreFirstLineOffset = $options['raw'] ? 0 : 7;
			$errMsgBeautifier = new LilypondErrorMessageBeautifier( $scoreFirstLineOffset );

			$stdout = $errMsgBeautifier->beautifyMessage( $stdout );
		}
		self::throwCallException(
			$message[0],
			$message[1],
			$stdout
		);
	}

	/**
	 * Get error information from the output returned by scripts/synth.sh
	 * and throw a relevant error.
	 *
	 * @throws ScoreException
	 */
	private static function throwSynthException( string $stdout ): never {
		$message = self::extractMessage( $stdout );
		if ( !$message ) {
			$message = [ 'score-audioconversionerr', [] ];
		}
		self::throwCallException(
			$message[0],
			$message[1],
			$stdout
		);
	}

	/**
	 * Parse the script return value and extract any mw-msg lines. Modify the
	 * text to remove the lines. Return the first mw-msg line as a message
	 * key and parameters. If there was no mw-msg line, return null.
	 *
	 * @param string &$stdout
	 * @return array|null
	 */
	private static function extractMessage( string &$stdout ) {
		$filteredStdout = '';
		$messageParams = [];
		foreach ( explode( "\n", $stdout ) as $line ) {
			if ( preg_match( '/^mw-msg:\t/', $line ) ) {
				if ( !$messageParams ) {
					$messageParams = array_slice( explode( "\t", $line ), 1 );
				}
			} else {
				if ( $filteredStdout !== '' ) {
					$filteredStdout .= "\n";
				}
				$filteredStdout .= $line;
			}
		}
		$stdout = $filteredStdout;
		if ( $messageParams ) {
			$messageName = array_shift( $messageParams );
			// Used messages:
			// - score-abc2lynotexecutable
			// - score-abcconversionerr
			// - score-notexecutable
			// - score-compilererr
			// - score-scripterr
			// - score-readerr
			// - score-pregreplaceerr
			// - score-audioconversionerr
			// - score-soundfontnotexists
			// - score-fallbacknotexecutable
			// - score-lamenotexecutable
			return [ $messageName, $messageParams ];
		} else {
			return null;
		}
	}

	/**
	 * Extract the size of a generated LilyPond image.
	 *
	 * SVG emitted by LilyPond 2.24 has width and height specified in points at
	 * approximately 72 DPi. PNG files are emitted at 101 DPi, so we multiply by a
	 * factor to retrieve plausible px values for the img tag width and height
	 * attributes. Older versions may emit dimensions in millimetres, in which case
	 * we convert to points first.
	 *
	 * For example, an A4 page (by definition 210 × 297 mm) is generated by
	 * Lilypond as a PNG image with 835 × 1181 pixels, but the SVG generated has
	 * the dimensions given in attributes as width="596pt" height="843pt" with or
	 * without the "pt" depending on the version of LilyPond.
	 *
	 * @param string $filename The SVG file to inspect
	 * @return array Pair of ints as (width, height)
	 */
	public static function imageSize( string $filename ): array {
		$PT_PER_MM = ( 843 / 297 + 596 / 210 ) / 2;
		$PT_SCALING = 101 / 72.0825;

		try {
			$svg = new SVGReader( $filename );

			$attr_width = $svg->getMetadata()['originalWidth'];
			$attr_height = $svg->getMetadata()['originalHeight'];
			$scale_factor = $PT_SCALING;

			// adjust scaling if SVG dimensions are in millimetres, e.g. width="250.00mm"
			if ( str_contains( $attr_width, 'mm' ) && str_contains( $attr_height, 'mm' ) ) {
				$scale_factor *= $PT_PER_MM;
			}

			// use int cast to extract numerical value from unit string, e.g. width="190pt"
			$width = (int)$attr_width;
			$height = (int)$attr_height;

			if ( !$width || !$height ) {
				self::debug( "imageSize: zero dimensions or not found in SVG '$filename'\n" );
				return [ 0, 0 ];
			}

			return [
				(int)round( $width * $scale_factor ),
				(int)round( $height * $scale_factor ),
			];
		} catch ( InvalidSVGException $e ) {
			// Invalid SVG handled elsewhere with assertSvgIsSafe, so just return here
			self::debug( "imageSize: SVG file '$filename' invalid: " . $e->getMessage() );
			return [ 0, 0 ];
		}
	}

	private static function getPaperCode( array $paperConfig = [] ): string {
		$config = array_merge( [
			"indent" => "0\\mm",
		], $paperConfig );

		$paperCode = "\\paper {\n";
		foreach ( $config as $key => $value ) {
			$paperCode .= "\t$key = $value\n";
		}
		$paperCode .= "}";

		return $paperCode;
	}

	/**
	 * Embeds simple LilyPond code in a score block.
	 *
	 * @param string $lilypondCode Simple LilyPond code.
	 * @param string $noteLanguage Language of notes.
	 * @param string $paperCode
	 *
	 * @return string Raw lilypond code.
	 *
	 * @throws ScoreException if determining the LilyPond version fails.
	 */
	private static function embedLilypondCode( string $lilypondCode, string $noteLanguage, string $paperCode ): string {
		$version = self::getLilypondVersion();

		// Check if parameters have already been supplied (hybrid-raw mode)
		$options = "";
		if ( !str_contains( $lilypondCode, "\\layout" ) ) {
			$options .= "\\layout { }\n";
		}
		if ( !str_contains( $lilypondCode, "\\midi" ) ) {
			$options .= <<<LY
	\\midi {
		\\context { \Score tempoWholesPerMinute = #(ly:make-moment 100 4) }
	}
LY;
		}

		/* Raw code. In Scheme, ##f is false and ##t is true. */
		/* Set the default MIDI tempo to 100, 60 is a bit too slow */
		return <<<LILYPOND
\\header {
	tagline = ##f
}
\\version "$version"
\\language "$noteLanguage"
\\score {

$lilypondCode
$options

}
$paperCode
LILYPOND;
	}

	/**
	 * Generates an audio file from a MIDI file using fluidsynth with TiMidity as fallback.
	 *
	 * @param string $sourceFile The local filename of the MIDI file
	 * @param array $options array of rendering options.
	 * @param string $remoteDest The backend storage path to upload the audio file to
	 * @param array &$metaData Array with metadata information
	 *
	 * @throws ScoreException if an error occurs.
	 */
	private static function generateAudio(
		string $sourceFile, array $options, string $remoteDest, array &$metaData
	): void {
		global $wgScoreFluidsynth, $wgScoreSoundfont, $wgScoreLame, $wgScoreDisableExec,
			$wgScoreEnvironment, $wgShellboxShell, $wgPhpCli;

		if ( $wgScoreDisableExec ) {
			throw new ScoreDisabledException();
		}

		// Working environment
		$factoryDir = $options['factory_directory'];
		self::createDirectory( $factoryDir, 0700 );
		$factoryFile = "$factoryDir/file.mp3";

		// Run FluidSynth and LAME
		$command = self::boxedCommand()
			->routeName( 'score-fluidsynth' )
			->params(
				$wgShellboxShell,
				'scripts/synth.sh'
			)
			->environment( [
				'SCORE_FLUIDSYNTH' => $wgScoreFluidsynth,
				'SCORE_SOUNDFONT' => $wgScoreSoundfont,
				'SCORE_LAME' => $wgScoreLame,
				'SCORE_PHP' => $wgPhpCli
			] + $wgScoreEnvironment )
			->inputFileFromFile( 'file.midi', $sourceFile )
			->outputFileToFile( 'file.mp3', $factoryFile )
			->includeStderr()
			// 150 MB max. filesize (for large MIDIs)
			->fileSizeLimit( 150 * 1024 * 1024 );

		self::addScript( $command, 'synth.sh' );
		self::addScript( $command, 'getWavDuration.php' );

		$result = $command->execute();

		if ( ( $result->getExitCode() != 0 ) || !$result->wasReceived( 'file.mp3' ) ) {
			self::throwSynthException( $result->getStdout() );
		}

		// Move file to the final destination
		$backend = self::getBackend();
		$status = $backend->doQuickOperation( [
			'op' => 'store',
			'src' => $factoryFile,
			'dst' => $remoteDest
		] );

		if ( !$status->isOK() ) {
			throw new ScoreBackendException( $status );
		}

		// Create metadata json
		$metaData[basename( $remoteDest )]['length'] = self::getDurationFromScriptOutput(
			$result->getStdout() );
		$dstFileName = "{$options['file_name_prefix']}.json";
		$dest = "{$options['dest_storage_path']}/$dstFileName";

		// Store metadata in backend
		$backend = self::getBackend();
		$status = $backend->doQuickOperation( [
			'op' => 'create',
			'content' => FormatJson::encode( $metaData ),
			'dst' => $dest
		] );

		if ( !$status->isOK() ) {
			throw new ScoreBackendException( $status );
		}
	}

	/**
	 * Get the duration of the audio file from the script stdout
	 *
	 * @param string $stdout The script output
	 * @return float duration in seconds
	 */
	private static function getDurationFromScriptOutput( string $stdout ): float {
		if ( preg_match( '/^wavDuration: ([0-9.]+)$/m', $stdout, $m ) ) {
			return (float)$m[1];
		} else {
			return 0.0;
		}
	}

	/**
	 * Deletes a local directory with no subdirectories with all files in it.
	 *
	 * @param string $dir Local path to the directory that is to be deleted.
	 *
	 * @return bool true on success, false on error
	 */
	private static function eraseDirectory( string $dir ): bool {
		if ( file_exists( $dir ) ) {
			// @phan-suppress-next-line PhanPluginUseReturnValueInternalKnown
			array_map( 'unlink', glob( "$dir/*", GLOB_NOSORT ) );
			$rc = rmdir( $dir );
			if ( !$rc ) {
				self::debug( "Unable to remove directory $dir\n." );
			}
			return $rc;
		}

		/* Nothing to do */
		return true;
	}

	/**
	 * Writes the specified message to the Score debug log.
	 *
	 * @param string $msg message to log.
	 */
	private static function debug( string $msg ): void {
		wfDebugLog( 'Score', $msg );
	}

}
