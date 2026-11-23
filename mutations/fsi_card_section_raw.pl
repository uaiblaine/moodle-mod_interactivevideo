# FSI_CARD_SECTION_RAW: the default card prints the section name it is given as markup, in its label and its text.
BEGIN {
    $from = q~{{displayoptions.sectionname}}{{/str}}">#{{displayoptions.sectionname}}~;
    $to = q~{{{displayoptions.sectionname}}}{{/str}}">#{{{displayoptions.sectionname}}}~;
}
s/\Q$from\E/$to/;
