def runTests(def name = "tests") {
    fileOperations([folderDeleteOperation('.reports'), folderCreateOperation('.reports')])

    catchError(stageResult: 'UNSTABLE', buildResult: 'UNSTABLE', catchInterruptions: false) {
        exec "composer update --no-interaction --no-progress --prefer-lowest"

        exec "php vendor/bin/phpunit --log-junit .reports/${name}.xml"
    }

    junit(testResults: '.reports/*.xml', allowEmptyResults: true)
}

def runTestsOnUnityAgent() {
    withCredentials([
        usernamePassword(credentialsId: 'Slothsoft-Unity', usernameVariable: 'UNITY_CREDENTIALS_USR', passwordVariable: 'UNITY_CREDENTIALS_PSW'),
        usernamePassword(credentialsId: 'Slothsoft-Google', usernameVariable: 'EMAIL_CREDENTIALS_USR', passwordVariable: 'EMAIL_CREDENTIALS_PSW')
    ]) {
        withUnity {
            runTests()
        }
    }
}

pipeline {
    agent none
    options {
        disableConcurrentBuilds()
        disableResume()
        disableRestartFromStage()
    }
    environment {
        COMPOSER = ''
        COMPOSER_VENDOR_DIR = ''
        JENKINS_UNITY_ENV = 'COMPOSER:COMPOSER_VENDOR_DIR:UNITY_CREDENTIALS_USR:UNITY_CREDENTIALS_PSW:EMAIL_CREDENTIALS_USR:EMAIL_CREDENTIALS_PSW:EMAIL_TEST_TIME:EMAIL_TEST_CODE'
        COMPOSER_PROCESS_TIMEOUT = '3600'
        EMAIL_TEST_TIME = '1745158411'
        EMAIL_TEST_CODE = '177824'
        UNITY_LOGGING = ''
    }
    stages {
        stage('Linux') {
            agent {
                label 'unity && linux'
            }
            steps {
                script {
                    runTestsOnUnityAgent()
                }
            }
        }
        stage('Windows') {
            agent {
                label 'unity && windows'
            }
            steps {
                script {
                    runTestsOnUnityAgent()
                }
            }
        }
    }
}
