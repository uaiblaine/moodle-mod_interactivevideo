# F_view_reads_raw_preview: view.php takes preview from the request instead of the helper.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$preview = interactivevideo_util::resolve_preview($previewrequested, $modulecontext);~;
    $to = q~$preview = $previewrequested;~;
}
s/\Q$from\E/$to/;
