# FSA_report_title_raw: The course page's report dialogue puts the activity name into its title unescaped.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$('<div>')
                    .text(String($(this).attr('data-title') ?? '')).html())~;
    $to = q~$(this).attr('data-title'))~;
}
s/\Q$from\E/$to/;
