allprojects {
    repositories {
        google()
        mavenCentral()
    }
}

val newBuildDir: Directory =
    rootProject.layout.buildDirectory
        .dir("../../build")
        .get()
rootProject.layout.buildDirectory.value(newBuildDir)

subprojects {
    val newSubprojectBuildDir: Directory = newBuildDir.dir(project.name)
    project.layout.buildDirectory.value(newSubprojectBuildDir)
}
subprojects {
    afterEvaluate {
        extensions.findByName("android")?.let { ext ->
            val cls = ext.javaClass
            val getSdk = cls.methods.firstOrNull { it.name == "getCompileSdk" && it.parameterCount == 0 }
            val current = (getSdk?.invoke(ext) as? Number)?.toInt() ?: 0
            if (current < 36) {
                val setSdk = cls.methods.firstOrNull { it.name == "setCompileSdk" && it.parameterCount == 1 }
                val setVer = cls.methods.firstOrNull { it.name == "compileSdkVersion" && it.parameterCount == 1 && it.parameterTypes[0] == Int::class.javaPrimitiveType }
                if (setSdk != null) {
                    setSdk.invoke(ext, 36)
                } else if (setVer != null) {
                    setVer.invoke(ext, 36)
                }
            }
        }
    }
}
subprojects {
    project.evaluationDependsOn(":app")
}

tasks.register<Delete>("clean") {
    delete(rootProject.layout.buildDirectory)
}
