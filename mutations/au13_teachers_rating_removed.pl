# AU13_TEACHERS_RATING_REMOVED: the ratings a teacher gave go too.
BEGIN {
    $from = q~if (self::rated_by_plugin((int) $item->id, $userid, 'mod/' . $modname)) {~;
    $to = q~if (true) {~;
}
s/\Q$from\E/$to/;
