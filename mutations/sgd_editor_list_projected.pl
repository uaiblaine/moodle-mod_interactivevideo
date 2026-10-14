# SGD_editor_list_projected: An editor receives the projected list too.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~    public static function project_items_for_viewer(array $items, \context $context): array {
        if (has_capability(static::item_edit_capability(), $context)) {~;
    $to = q~    public static function project_items_for_viewer(array $items, \context $context): array {
        if (false) {~;
}
s/\Q$from\E/$to/;
