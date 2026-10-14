# U_picker_name_raw: Put the content bank item name into the picker unescaped.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        return s(format_string($name, true, ['context' => $context, 'escape' => false]));~;
    $to = q~        return $name;~;
}
s/\Q$from\E/$to/;
