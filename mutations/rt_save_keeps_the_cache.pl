# RT_SAVE_KEEPS_THE_CACHE: the rich text save leaves the old interaction list cached.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        \\interactivevideo_util::invalidate_items_cache($fromform->annotationid);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
