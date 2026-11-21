# FSI_cardonly_label_formatted: The card-only design's open-video label takes the formatted name raw.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~{{#str}}openvideo, mod_interactivevideo, {{plainname}}{{/str}}~;
    $to = q~{{#str}}openvideo, mod_interactivevideo, {{{formattedname}}}{{/str}}~;
}
s/\Q$from\E/$to/;
