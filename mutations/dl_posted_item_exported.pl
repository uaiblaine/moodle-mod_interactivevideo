# DL_POSTED_ITEM_EXPORTED: the exported content bank item is the posted one.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$contentid = (int) ($contentids[$annotation->id] ?? 0);~;
    $to = q~$contentid = $annotation->contentid ?? 0;~;
}
s/\Q$from\E/$to/;
