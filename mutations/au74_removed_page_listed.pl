# AU74_REMOVED_PAGE_LISTED: the chapter list offers a page that was removed.
BEGIN {
    $from = q~state.config.iseditor || state.sequence.includes(String(item.id))~;
    $to = q~true~;
}
s/\Q$from\E/$to/;
