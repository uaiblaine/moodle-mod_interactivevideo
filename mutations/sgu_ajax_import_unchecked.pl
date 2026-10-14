# SGU_ajax_import_unchecked: ajax.php import_annotations resolves its source without the edit check.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        [$sourcecm, $sourcecontext] = interactivevideo_util::require_import_source_access($sourceinstance);~;
    $to = q~        [$sourcecm, $sourcecontext] = interactivevideo_util::resolve_instance_context($sourceinstance);~;
}
s/\Q$from\E/$to/;
