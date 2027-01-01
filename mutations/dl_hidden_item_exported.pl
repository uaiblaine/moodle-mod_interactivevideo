# DL_HIDDEN_ITEM_EXPORTED: an item the content bank hides from the exporter is packed.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$usable = $contentid > 0 && \\ivplugin_contentbank\\main::can_use_content($contentid, (int) $courseid);~;
    $to = q~$usable = $contentid > 0;~;
}
s/\Q$from\E/$to/;
