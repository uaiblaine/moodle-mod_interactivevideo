# BU_STALE_LIST_AFTER_COMMIT: a list another request cached before the commit stays.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        // Another request reads the table without these rows until the commit, and caches what it read.
        \\interactivevideo_util::invalidate_items_cache((int) $cm->instance);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
