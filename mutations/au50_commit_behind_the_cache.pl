# AU50_COMMIT_BEHIND_THE_CACHE: an import does not drop the list cached before its commit.
BEGIN {
    $from = q~        \interactivevideo_util::invalidate_items_cache((int) $cm->instance);
        $fromform->new~;
    $to = q~        $fromform->new~;
}
s/\Q$from\E/$to/;
