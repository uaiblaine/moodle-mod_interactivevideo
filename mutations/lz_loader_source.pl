# LZ_LOADER_SOURCE: the loader under the old name defines the library itself instead of its -lazy module.
BEGIN {
    $from = q~define(['mod_interactivevideo/player/hls-lazy'], function(library) {~;
    $to = q~define(['jquery'], function(library) {~;
}
s/\Q$from\E/$to/;
