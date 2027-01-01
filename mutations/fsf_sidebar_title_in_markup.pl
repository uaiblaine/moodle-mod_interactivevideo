# FSF_sidebar_title_in_markup: The sidebar writes its tooltip HTML inside a quoted title attribute again.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~data${isBS5 ? '-bs' : ''}-html="true"
            data-id=~;
    $to = q~data${isBS5 ? '-bs' : ''}-html="true" title="<i class='${prop.icon} iv-mr-2'></i>${annotation.formattedtitle}"
            data-id=~;
}
s/\Q$from\E/$to/;
