# BU_FOREIGN_ITEM_KEPT: an imported interaction keeps the item of another course.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~                    && !\\ivplugin_contentbank\\main::can_use_content((int) ($annotation->contentid ?? 0), (int) $cm->course)
~;
    $to = q~                    && false
~;
}
s/\Q$from\E/$to/;
