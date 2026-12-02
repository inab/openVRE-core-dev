<?php

namespace OpenVRE;


enum Launcher: string
{
    case SGE = "SGE";
    case docker_SGE = "docker_SGE";
    case docker_SGE_EGA = "docker_SGE_EGA";
    case slurm = "Slurm_Singularity";
    case kubernetes_native = "kubernetes_native";
    // Saved on Kubernetes jobs instead of kubernetes_native (the site's launcher),
    // so that status and stop requests reach the right backend.
    case kubernetes_batch = "kubernetes_batch";
    case kubernetes_interactive = "kubernetes_interactive";
}
