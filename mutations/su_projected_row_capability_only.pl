# SU_projected_row_capability_only: an item row is sent whole by the capability alone.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~    public static function project_item_for_viewer($item, \\context $context) {
        if (\\mod_interactivevideo\\local\\coursestaff::is_staff($context, static::item_edit_capability())) {~;
    $to = q~    public static function project_item_for_viewer($item, \\context $context) {
        if (has_capability(static::item_edit_capability(), $context)) {~;
}
s/\Q$from\E/$to/;
