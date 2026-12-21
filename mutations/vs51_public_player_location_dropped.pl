# VS51_public_player_location_dropped.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$collection->add_external_location_link('bunnystream', [~;
    $to = q~$collection->add_external_location_link('bunnystreamgone', [~;
}
s/\Q$from\E/$to/;
