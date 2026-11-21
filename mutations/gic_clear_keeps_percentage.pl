# GIC_clear_keeps_percentage: clearing an interaction writes the row without its recomputed percentage.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~                'completionpercentage',
                'timecompleted',
            ]);
            self::set_userprogress_cache($completion);~;
    $to = q~                'timecompleted',
            ]);
            self::set_userprogress_cache($completion);~;
}
s/\Q$from\E/$to/;
