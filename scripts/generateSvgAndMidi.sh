#!/bin/sh

# Get parameters from environment

export SCORE_ABC2LY="${SCORE_ABC2LY:-abc2ly}"
export SCORE_LILYPOND="${SCORE_LILYPOND:-lilypond}"
export SCORE_PHP="${SCORE_PHP:-php}"

errorExit() {
	printf 'mw-msg:' 1>&2
	for arg in "$@"; do
		printf '\t%s' "$arg" 1>&2
	done
	printf '\n' 1>&2
	exit 1
}

traceExec() {
	echo + "$*" 1>&2
	"$@"
	status="$?"
}

runPhp() {
	traceExec "$SCORE_PHP" "$@"
	if [ "$status" -ne 0 ]; then
		if [ "$status" -eq 20 ]; then
			# Error already shown
			exit 1
		fi
		errorExit score-scripterr "$1" "$status"
	fi
}

generateLyFromAbc() {
	if [ ! -x "$SCORE_ABC2LY" ]; then
		errorExit score-abc2lynotexecutable "$SCORE_ABC2LY"
	fi
	traceExec "$SCORE_ABC2LY" -s -o file.ly file.abc
	if [ "$status" -ne 0 ]; then
		errorExit score-abcconversionerr
	fi
	runPhp scripts/removeTagline.php file.ly
}

runLilypond() {
	if [ ! -x "$SCORE_LILYPOND" ]; then
		errorExit score-notexecutable "$SCORE_LILYPOND"
	fi

	# Reduce the GC yield to 25% since testing indicates that this will
	# reduce memory usage by a factor of 3 or so with minimal impact on
	# CPU time. Tested with http://www.mutopiaproject.org/cgibin/piece-info.cgi?id=108
	# Note that if Lilypond is compiled against Guile 2.0+, this
	# probably won't do anything.
	LILYPOND_GC_YIELD=25 \

	# LilyPond with libcairo (since 2.23.82) generates SVG directly.
	traceExec "$SCORE_LILYPOND" \
		-dmidi-extension=midi \
		-dno-use-paper-size-for-page -dbackend=cairo \
		--svg \
		--header=texidoc \
		--loglevel=ERROR \
		file.ly

	if [ "$status" -ne 0 ]; then
		errorExit score-compilererr
	fi
}

if [ -e file.abc ]; then
	generateLyFromAbc
fi
runLilypond
