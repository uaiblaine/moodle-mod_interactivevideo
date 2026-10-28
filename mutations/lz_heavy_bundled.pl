# LZ_HEAVY_BUNDLED: a declared vendored module over 50 KB keeps its plain name (editannotation stands in).
BEGIN {
    $from = q~<location>amd/src/libraries/jquery-ui-lazy.js</location>~;
    $to = q~<location>amd/src/editannotation.js</location>~;
}
s/\Q$from\E/$to/;
