# AU72_CHAPTER_TARGET_AS_STORED: a chapter looks for a page called by its stored target.
BEGIN {
    $from = q~.replace('@@ANNOID#', '')~;
    $to = q~~;
}
s/\Q$from\E/$to/;
