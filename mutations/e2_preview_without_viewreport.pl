# E2_preview_without_viewreport: Refuse preview to a holder of only the report capability.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        $editororreporter = ['mod/interactivevideo:edit', 'mod/interactivevideo:viewreport'];~;
    $to = q~        $editororreporter = ['mod/interactivevideo:edit'];~;
}
s/\Q$from\E/$to/;
