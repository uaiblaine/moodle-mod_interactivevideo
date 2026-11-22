# STJ_cap_setting_unbounded: A forced window cap is taken as it is, outside the setting's bounds.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~return min(self::MAX_WINDOWS_SETTING, max(self::MIN_WINDOWS_SETTING, (int) $value));~;
    $to = q~return (int) $value;~;
}
s/\Q$from\E/$to/;
