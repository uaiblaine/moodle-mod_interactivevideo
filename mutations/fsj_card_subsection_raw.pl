# FSJ_CARD_SUBSECTION_RAW: the default card prints the subsection it is given as markup.
BEGIN {
    $from = q~subsection-tag">{{displayoptions.subsection}}~;
    $to = q~subsection-tag">{{{displayoptions.subsection}}}~;
}
s/\Q$from\E/$to/;
