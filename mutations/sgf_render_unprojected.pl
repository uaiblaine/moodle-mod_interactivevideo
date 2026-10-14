# SGF_render_unprojected: get_content() is handed the stored row for a learner.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        $item = self::project_item_for_viewer($item, $context);
        if ($item === null) {
            return '';
        }
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
