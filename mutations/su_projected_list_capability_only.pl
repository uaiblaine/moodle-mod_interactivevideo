# SU_projected_list_capability_only: an item list is sent whole by the capability alone.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~    public static function project_items_for_viewer(array $items, \\context $context): array {
        if (\\mod_interactivevideo\\local\\coursestaff::is_staff($context, static::item_edit_capability())) {~;
    $to = q~    public static function project_items_for_viewer(array $items, \\context $context): array {
        if (has_capability(static::item_edit_capability(), $context)) {~;
}
s/\Q$from\E/$to/;
