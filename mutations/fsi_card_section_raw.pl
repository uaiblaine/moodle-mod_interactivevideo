# FSI_card_section_raw: the default card prints the section name it is given as markup, in its label and its text.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~aria-label="Section: {{displayoptions.sectionname}}">#{{displayoptions.sectionname}}~;
    $to = q~aria-label="Section: {{{displayoptions.sectionname}}}">#{{{displayoptions.sectionname}}}~;
}
s/\Q$from\E/$to/;
