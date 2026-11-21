# FSJ_card_name_formatted: The card's plain name is the formatted one.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~'plainname' => \mod_interactivevideo\local\sink_text::plain_name($cm->name),~;
    $to = q~'plainname' => format_string($cm->name),~;
}
s/\Q$from\E/$to/;
