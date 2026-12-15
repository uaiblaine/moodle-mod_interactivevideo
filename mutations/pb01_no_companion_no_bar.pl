# Without the companion, or with one too old to ask, the form draws no bar.
s/(!method_exists\(\$api, 'player_shows_play'\)\) \{\n +return )true/$1false/;
