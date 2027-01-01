# FSI_cardonly_label_formatted: the card-only design's open-video label takes the formatted name raw.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~aria-label="Open video: {{plainname}}"~;
    $to = q~aria-label="Open video: {{{formattedname}}}"~;
}
s/\Q$from\E/$to/;
