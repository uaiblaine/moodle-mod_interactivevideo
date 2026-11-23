# ECZ_DEADLINE_DROPS_UNREAD_TRACKS: the streams the deadline leaves unread lose the tracks an earlier read wrote.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~                    foreach (array_slice($streams, $i) as $unread) {
                        if (isset($kept[$unread['stream']])) {
                            $listed[] = $kept[$unread['stream']];
                        }
                    }
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
