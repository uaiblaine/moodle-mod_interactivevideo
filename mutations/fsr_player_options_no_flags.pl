# FSR_player_options_no_flags: The player's display options are encoded without the HEX flags.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~json_encode($moduleinstance->displayoptions, $inlineflags)~;
    $to = q~json_encode($moduleinstance->displayoptions)~;
}
s/\Q$from\E/$to/;
