# Loaded by /etc/profile for IDE login shells and the editor's environment probe.
# Use the managed bin directory before tools supplied by the base image.
case "${VISION_PROFILE:-}" in
    node|python|php|go)
        case ":${PATH}:" in
            *":/nix/vision/$VISION_PROFILE/bin:"*) ;;
            *) export PATH="/nix/vision/$VISION_PROFILE/bin:$PATH" ;;
        esac
        ;;
esac
