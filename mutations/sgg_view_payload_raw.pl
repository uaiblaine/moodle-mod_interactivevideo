# SGG_view_payload_raw: view.php embeds the raw rows in the player's inline payload.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$inlineitems = interactivevideo_util::get_items_for_viewer($cm->instance, $modulecontext);~;
    $to = q~$inlineitems = array_values(interactivevideo_util::get_items($cm->instance, $modulecontext->id));~;
}
s/\Q$from\E/$to/;
