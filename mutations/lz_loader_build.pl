# LZ_LOADER_BUILD: the shipped loader build no longer depends on the -lazy module (a stale bundle).
BEGIN {
    $from = q~["mod_interactivevideo/player/dash-lazy"]~;
    $to = q~[]~;
}
s/\Q$from\E/$to/;
