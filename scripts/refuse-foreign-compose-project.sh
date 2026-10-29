#!/usr/bin/env bash
# Stop a second checkout from recreating this Compose project.
# compose.yaml pins the project name, so Sail commands from another
# directory would otherwise replace the containers that are already running.

refuse_foreign_compose_project() {
    local root="$1"
    local project_name container mounted

    project_name="$(awk 'NR==1 && $1=="name:" { print $2; exit }' "${root}/compose.yaml")"
    if [[ -z "${project_name}" ]]; then
        echo "compose.yaml must set the Compose project name on its first line."
        exit 1
    fi

    container="${project_name}-laravel.test-1"
    if ! docker inspect "${container}" >/dev/null 2>&1; then
        return 0
    fi

    mounted="$(docker inspect "${container}" --format '{{range .Mounts}}{{if eq .Destination "/var/www/html"}}{{.Source}}{{end}}{{end}}')"
    if [[ "${mounted}" == "${root}" ]]; then
        return 0
    fi

    echo "Compose project ${project_name} is already running from:"
    echo "  ${mounted:-an unknown directory}"
    echo "This checkout is:"
    echo "  ${root}"
    echo "Starting or stopping it would change that stack. Change the name in compose.yaml and the published ports in .env first."
    exit 1
}
