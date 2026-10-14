# SGH_ajax_payload_raw: ajax.php get_items answers with the raw rows.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        echo json_encode(interactivevideo_util::get_items_for_viewer($id, $modulecontext));~;
    $to = q~        echo json_encode(array_values(interactivevideo_util::get_items($id, $modulecontext->id)));~;
}
s/\Q$from\E/$to/;
