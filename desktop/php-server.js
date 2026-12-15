const { spawn } = require("node:child_process");
const fs = require("node:fs");
const net = require("node:net");
const path = require("node:path");

function findAvailablePort() {
  return new Promise((resolve, reject) => {
    const probe = net.createServer();
    probe.once("error", reject);
    probe.listen(0, "127.0.0.1", () => {
      const { port } = probe.address();
      probe.close((error) => error ? reject(error) : resolve(port));
    });
  });
}

function waitForServer(url, child, timeoutMs = 20000) {
  const startedAt = Date.now();

  return new Promise((resolve, reject) => {
    const check = async () => {
      if (child.exitCode !== null) {
        reject(new Error("The PHP web server stopped before the CRM was ready."));
        return;
      }

      try {
        const response = await fetch(url);
        if (response.status < 600) {
          resolve();
          return;
        }
      } catch {
        // PHP may need a few moments to bind to its local port.
      }

      if (Date.now() - startedAt > timeoutMs) {
        reject(new Error("Timed out while starting the local PHP server."));
        return;
      }

      setTimeout(check, 300);
    };

    check();
  });
}

async function startPhpServer(crmRoot) {
  const bundledPhp = process.resourcesPath
    ? path.join(process.resourcesPath, "php", "php.exe")
    : "";
  const candidates = [process.env.ITOL_PHP_PATH, bundledPhp, "php"].filter(Boolean);
  const phpExecutable = candidates.find(candidate => candidate === "php" || fs.existsSync(candidate));
  if (!phpExecutable) {
    throw new Error("PHP runtime was not found. Install PHP 8+ or configure ITOL_PHP_PATH.");
  }
  const port = await findAvailablePort();
  const url = `http://127.0.0.1:${port}`;

  const child = spawn(
    phpExecutable,
    ["-S", `127.0.0.1:${port}`, "-t", crmRoot],
    {
      cwd: crmRoot,
      windowsHide: true,
      stdio: "ignore",
      env: {
        ...process.env,
        APP_ENV: "desktop",
        APP_DEBUG: "false"
      }
    }
  );

  child.once("error", (error) => {
    console.error("Unable to launch PHP:", error);
  });

  await waitForServer(url + "/pages/Login.php", child);
  return { child, url };
}

function stopPhpServer(server) {
  if (!server?.child || server.child.killed) return Promise.resolve();

  return new Promise((resolve) => {
    const child = server.child;
    const timer = setTimeout(() => {
      child.kill();
      resolve();
    }, 3000);

    child.once("exit", () => {
      clearTimeout(timer);
      resolve();
    });

    child.kill();
  });
}

module.exports = { startPhpServer, stopPhpServer };
