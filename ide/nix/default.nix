# Build these profiles once on the IDE builder. Workspaces mount them read-only.
{ pkgs ? import <nixpkgs> {} }:
let
  profile = name: tools: pkgs.buildEnv {
    name = "vision-dev-${name}";
    paths = [ pkgs.gitMinimal pkgs.jq pkgs.bashInteractive ] ++ tools;
    pathsToLink = [ "/bin" "/share/man" ];
    extraOutputsToInstall = [];
  };
in {
  node = profile "node" [ pkgs.nodejs_22 ];
  python = profile "python" [ pkgs.python3 pkgs.sqlite ];
  php = profile "php" [ pkgs.php84 ];
  go = profile "go" [ pkgs.go ];
}
