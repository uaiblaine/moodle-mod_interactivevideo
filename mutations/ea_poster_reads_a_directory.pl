# EA_POSTER_READS_A_DIRECTORY: the card of an activity whose poster area is empty is given its directory entry.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            'posterimage',
            0,
            'filesize DESC',
            false
~;
    $to = q~            'posterimage',
            0,
            'filesize DESC',
~;
}
s/\Q$from\E/$to/;
