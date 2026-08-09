\header {
	tagline = ##f
}
\version "2.24.4"
\score {
    {
      \new Staff \with { \omit Score.TimeSignature }
      \clef treble \key c \major
      \cadenzaOn \omit Stem
      s4 ^ \markup "in B♭"
      \arpeggioBracket <cis d'''>1 \arpeggio
      \once \hide r1
      \clef bass
      \arpeggioBracket <b,, c''>1 \arpeggio
      ^ \markup "sounds"
      e,,4 \finger \markup \text "pedal" \glissando bes,,4 s
    }
}
