# SGE_editor_row_projected: An editor renders the projected row too.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~    public static function project_item_for_viewer($item, \context $context) {
        if (\\mod_interactivevideo\\local\\coursestaff::is_staff($context, static::item_edit_capability())) {~;
    $to = q~    public static function project_item_for_viewer($item, \context $context) {
        if (false) {~;
}
s/\Q$from\E/$to/;
