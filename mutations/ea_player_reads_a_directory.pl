# EA_PLAYER_READS_A_DIRECTORY: the player of an activity whose video area is empty is given its directory entry.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        'video',
        0,
        'filesize DESC',
        false
~;
    $to = q~        'video',
        0,
        'filesize DESC',
~;
}
s/\Q$from\E/$to/;
