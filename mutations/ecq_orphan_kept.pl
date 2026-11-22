# ECQ_ORPHAN_KEPT: a read that finds fewer tracks leaves the files its manifest no longer names.
BEGIN {
    $from = q~            self::prune($contenthash, $manifest['tracks']);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
