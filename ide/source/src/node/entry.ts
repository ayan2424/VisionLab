import { logger } from "@coder/logger"
import { optionDescriptions, parse, readConfigFile, setDefaults, shouldOpenInExistingInstance } from "./cli"
import { getVersionString, getVersionJsonString } from "./constants"
import { openInExistingInstance, runCodeServer, runCodeCli, shouldSpawnCliProcess } from "./main"
import { isChild, wrapper } from "./wrapper"

async function entry(): Promise<void> {
  // There's no need to check flags like --help or to spawn in an existing
  // instance for the child process because these would have already happened in
  // the parent and the child wouldn't have been spawned. We also get the
  // arguments from the parent so we don't have to parse twice and to account
  // for environment manipulation (like how PASSWORD gets removed to avoid
  // leaking to child processes).
  if (isChild(wrapper)) {
    const args = await wrapper.handshake()
    wrapper.preventExit()
    const server = await runCodeServer(args)
    wrapper.onDispose(() => server.dispose())
    return
  }

  const cliArgs = parse(process.argv.slice(2))
  // Informational commands must work on a read-only filesystem, without
  // creating credentials or writing a default configuration.
  if (cliArgs.help) {
    console.log(getVersionString())
    console.log("Usage  vision-dev [options] [workspace]")
    console.log("       vision-dev ./my-project")
    console.log("       vision-dev ./project.code-workspace")
    console.log("\nOptions")
    for (const description of optionDescriptions()) console.log("", description)
    return
  }
  if (cliArgs.version) {
    console.log(cliArgs.json ? getVersionJsonString() : getVersionString())
    return
  }

  const configArgs = await readConfigFile(cliArgs.config)
  const args = await setDefaults(cliArgs, configArgs)
  if (shouldSpawnCliProcess(args)) {
    logger.debug("Starting the vision.dev extension manager")
    return runCodeCli(args)
  }

  const socketPath = await shouldOpenInExistingInstance(cliArgs, args["session-socket"])
  if (socketPath) {
    logger.debug("Trying to open in existing instance")
    return openInExistingInstance(args, socketPath)
  }

  return wrapper.start(args)
}

entry().catch((error) => {
  logger.error(error.message)
  wrapper.exit(error)
})
