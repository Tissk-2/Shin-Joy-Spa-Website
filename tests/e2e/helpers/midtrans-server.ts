import { spawn, type ChildProcess } from "node:child_process";
import { connect } from "node:net";
import path from "node:path";
import {
  createMidtransTestingEnvironment,
  projectRoot,
} from "../testing-environment";

function isPortOpen(port: number): Promise<boolean> {
  return new Promise((resolve) => {
    const socket = connect({ host: "127.0.0.1", port });
    socket.once("connect", () => {
      socket.destroy();
      resolve(true);
    });
    socket.once("error", () => resolve(false));
  });
}

async function waitForPortToClose(
  port: number,
  timeoutMs = 10_000,
): Promise<void> {
  const deadline = Date.now() + timeoutMs;

  while (await isPortOpen(port)) {
    if (Date.now() >= deadline) {
      throw new Error(
        `Timed out waiting for the isolated Midtrans Laravel server on port ${port} to close.`,
      );
    }

    await new Promise((resolve) => setTimeout(resolve, 100));
  }
}

export class MidtransLaravelServer {
  private child: ChildProcess | null = null;
  private stderrOutput = "";
  public readonly port: number;
  public readonly baseUrl: string;
  public readonly env: Record<string, string>;

  constructor(mockBaseUrl: string, port = 8001) {
    this.port = port;
    this.baseUrl = `http://127.0.0.1:${port}`;
    this.env = createMidtransTestingEnvironment(this.baseUrl, mockBaseUrl);
  }

  public async start(timeoutMs = 30_000): Promise<string> {
    if (this.child) {
      return this.baseUrl;
    }

    const child = spawn(
      "php",
      [
        "-S",
        `127.0.0.1:${this.port}`,
        "../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php",
      ],
      {
        cwd: path.join(projectRoot, "public"),
        env: { ...process.env, ...this.env },
        shell: false,
        stdio: ["ignore", "pipe", "pipe"],
      },
    );

    this.child = child;
    this.stderrOutput = "";

    child.stdout?.resume();
    child.stderr?.on("data", (chunk: Buffer) => {
      this.stderrOutput += chunk.toString("utf8");
    });

    let exitedEarly = false;
    let earlyExitDetail = "";
    const onExit = (code: number | null, signal: NodeJS.Signals | null) => {
      exitedEarly = true;
      earlyExitDetail = `code=${code ?? "null"} signal=${signal ?? "null"}`;
    };
    const onError = (error: Error) => {
      exitedEarly = true;
      earlyExitDetail = error.message;
    };

    child.once("exit", onExit);
    child.once("error", onError);

    const deadline = Date.now() + timeoutMs;

    try {
      while (Date.now() < deadline) {
        if (exitedEarly) {
          throw new Error(
            `Isolated Midtrans Laravel server exited early (${earlyExitDetail}).\n${this.stderrOutput}`,
          );
        }

        try {
          const response = await fetch(`${this.baseUrl}/up`);
          if (response.status === 200) {
            return this.baseUrl;
          }
        } catch {
          // Server is still starting up.
        }

        await new Promise((resolve) => setTimeout(resolve, 150));
      }

      throw new Error(
        `Timed out waiting for ${this.baseUrl}/up to respond with HTTP 200.\n${this.stderrOutput}`,
      );
    } catch (error) {
      await this.stop();
      throw error;
    } finally {
      child.off("exit", onExit);
      child.off("error", onError);
    }
  }

  public async stop(): Promise<void> {
    const child = this.child;
    if (!child) {
      return;
    }

    this.child = null;

    if (child.exitCode === null && child.signalCode === null) {
      await new Promise<void>((resolve) => {
        const forceTimer = setTimeout(() => {
          if (child.exitCode === null && child.signalCode === null) {
            child.kill("SIGKILL");
          }
          resolve();
        }, 5_000);

        child.once("exit", () => {
          clearTimeout(forceTimer);
          resolve();
        });

        if (!child.kill()) {
          clearTimeout(forceTimer);
          resolve();
        }
      });
    }

    await waitForPortToClose(this.port);
  }
}
