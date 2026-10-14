# K_restore_never_relinks: Never keep the original item, even where the target course can use it.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            $this->task->is_samesite()
            && \\ivplugin_contentbank\\main::can_use_content(~;
    $to = q~            false
            && \\ivplugin_contentbank\\main::can_use_content(~;
}
s/\Q$from\E/$to/;
