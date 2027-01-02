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
  # The optional remote authentication module loads these three SONAMEs.
  # Limit its search directory to the required libraries.
  runtime = pkgs.runCommand "vision-dev-runtime" {} ''
    mkdir -p "$out/lib"
    ln -s ${pkgs.lib.getLib pkgs.krb5}/lib/libgssapi_krb5.so.2 "$out/lib/"
    ln -s ${pkgs.lib.getLib pkgs.krb5}/lib/libkrb5.so.3 "$out/lib/"
    ln -s ${pkgs.lib.getLib pkgs.e2fsprogs}/lib/libcom_err.so.2 "$out/lib/"
    for library in "$out"/lib/*; do test -f "$library" || exit 1; done
  '';
  node = profile "node" [ pkgs.nodejs_22 ];
  python = profile "python" [ pkgs.python3 pkgs.sqlite ];
  php = profile "php" [ pkgs.php84 ];
  go = profile "go" [ pkgs.go ];
}
