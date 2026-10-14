# SGT_import_source_view_only: An import reads its source with the view capability.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        require_capability('mod/interactivevideo:edit', $sourcecontext);~;
    $to = q~        require_capability('mod/interactivevideo:view', $sourcecontext);~;
}
s/\Q$from\E/$to/;
