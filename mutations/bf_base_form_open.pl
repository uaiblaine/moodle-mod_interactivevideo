# BF_BASE_FORM_OPEN: base_form itself, which declares no field, may create an interaction.
BEGIN {
    $from = q~        $refused = static::class === self::class;~;
    $to = q~        $refused = false;~;
}
s/\Q$from\E/$to/;
