# AU48_OLDER_LIST_CACHED: a list read before an edit stays in the cache.
BEGIN {
    $from = q~if (serialize($current) !== serialize($items)) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
