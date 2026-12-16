# VS30_editor_builds_its_id: the editor builds the module id itself again.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~PlayerLoader.load(type, url, function(VideoPlayer) {~;
    $to = q~require(['mod_interactivevideo/player/' + type], function(VideoPlayer) {~;
}
s/\Q$from\E/$to/;
