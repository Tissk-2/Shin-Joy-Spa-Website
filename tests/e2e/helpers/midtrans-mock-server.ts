import {
  createServer,
  type IncomingMessage,
  type Server,
  type ServerResponse,
} from "node:http";
import type { AddressInfo } from "node:net";
import { midtransTestDefaults } from "../testing-environment";

export type MidtransMockRefundMode = "success" | "acquirer_rejected";

export interface MidtransMockCall {
  method: string;
  path: string;
  orderId: string | null;
  authorizationValid: boolean;
  body: Record<string, unknown> | null;
  statusCode: number;
  timestamp: string;
}

function readBody(req: IncomingMessage): Promise<string> {
  return new Promise((resolve, reject) => {
    const chunks: Buffer[] = [];
    req.on("data", (chunk: Buffer) => chunks.push(chunk));
    req.on("end", () => resolve(Buffer.concat(chunks).toString("utf8")));
    req.on("error", reject);
  });
}

function sendJson(
  res: ServerResponse,
  statusCode: number,
  payload: Record<string, unknown>,
): void {
  const body = JSON.stringify(payload);
  res.writeHead(statusCode, {
    "Content-Type": "application/json",
    "Content-Length": Buffer.byteLength(body),
  });
  res.end(body);
}

export class MidtransMockServer {
  private server: Server | null = null;
  private refundMode: MidtransMockRefundMode = "success";
  private snapFailureRemaining = 0;
  private snapFailureStatusCode = 500;
  private calls: MidtransMockCall[] = [];
  private orders = new Map<
    string,
    { grossAmount: string; transactionStatus: string }
  >();
  private readonly expectedAuthorization: string;
  public baseUrl = "";

  constructor(
    private readonly port = 18081,
    serverKey: string = midtransTestDefaults.serverKey,
  ) {
    this.expectedAuthorization = `Basic ${Buffer.from(`${serverKey}:`).toString("base64")}`;
  }

  public setRefundMode(mode: MidtransMockRefundMode): void {
    this.refundMode = mode;
  }

  public setSnapFailureCount(count: number, statusCode = 500): void {
    this.snapFailureRemaining = Math.max(0, Math.trunc(count));
    this.snapFailureStatusCode = statusCode;
  }

  public getCalls(): MidtransMockCall[] {
    return [...this.calls];
  }

  public clearCalls(): void {
    this.calls = [];
  }

  public async start(): Promise<string> {
    if (this.server) {
      return this.baseUrl;
    }

    const server = createServer((req, res) => {
      void this.handleRequest(req, res);
    });

    await new Promise<void>((resolve, reject) => {
      server.once("error", reject);
      server.listen(this.port, "127.0.0.1", () => {
        server.off("error", reject);
        resolve();
      });
    });

    const address = server.address() as AddressInfo | null;
    if (!address) {
      throw new Error("MidtransMockServer failed to bind an address.");
    }

    this.server = server;
    this.baseUrl = `http://127.0.0.1:${address.port}`;
    return this.baseUrl;
  }

  public async stop(): Promise<void> {
    const server = this.server;
    if (!server) {
      return;
    }

    this.server = null;
    server.closeAllConnections?.();

    await new Promise<void>((resolve, reject) => {
      server.close((error) => {
        if (error) {
          reject(error);
        } else {
          resolve();
        }
      });
    });
  }

  private async handleRequest(
    req: IncomingMessage,
    res: ServerResponse,
  ): Promise<void> {
    const method = req.method ?? "GET";
    const url = new URL(req.url ?? "/", "http://127.0.0.1");
    const pathname = url.pathname;
    const authorizationValid =
      req.headers.authorization === this.expectedAuthorization;

    let body: Record<string, unknown> | null = null;
    const rawBody = await readBody(req);
    if (rawBody.trim() !== "") {
      try {
        const parsed = JSON.parse(rawBody) as unknown;
        if (parsed && typeof parsed === "object" && !Array.isArray(parsed)) {
          body = parsed as Record<string, unknown>;
        }
      } catch {
        this.recordCall(method, pathname, null, authorizationValid, null, 400);
        sendJson(res, 400, {
          status_code: "400",
          status_message: "Invalid JSON request body",
        });
        return;
      }
    }

    if (!authorizationValid) {
      this.recordCall(method, pathname, null, false, body, 401);
      sendJson(res, 401, {
        status_code: "401",
        status_message: "Access denied due to unauthorized transaction",
      });
      return;
    }

    if (method === "POST" && pathname === "/snap/v1/transactions") {
      const txDetails = body?.transaction_details;
      const orderId =
        txDetails &&
        typeof txDetails === "object" &&
        !Array.isArray(txDetails) &&
        typeof (txDetails as Record<string, unknown>).order_id === "string"
          ? ((txDetails as Record<string, unknown>).order_id as string)
          : "";

      if (orderId === "") {
        this.recordCall(method, pathname, null, true, body, 400);
        sendJson(res, 400, {
          error_messages: ["transaction_details.order_id is required"],
        });
        return;
      }

      if (this.snapFailureRemaining > 0) {
        this.snapFailureRemaining -= 1;
        this.recordCall(
          method,
          pathname,
          orderId,
          true,
          body,
          this.snapFailureStatusCode,
        );
        sendJson(res, this.snapFailureStatusCode, {
          status_code: String(this.snapFailureStatusCode),
          status_message: "Simulated temporary Midtrans Snap failure",
          error_messages: ["Simulated temporary Midtrans Snap failure"],
        });
        return;
      }

      const rawAmount = (txDetails as Record<string, unknown>).gross_amount;
      const grossAmount =
        typeof rawAmount === "number" || typeof rawAmount === "string"
          ? String(rawAmount)
          : "0";
      this.orders.set(orderId, {
        grossAmount,
        transactionStatus: "pending",
      });

      this.recordCall(method, pathname, orderId, true, body, 201);
      sendJson(res, 201, {
        token: `e2e-snap-token-${orderId}`,
        redirect_url: `https://app.sandbox.midtrans.com/snap/vtweb/${orderId}`,
      });
      return;
    }

    const expireMatch = pathname.match(/^\/v2\/([^/]+)\/expire$/);
    if (method === "POST" && expireMatch) {
      const orderId = decodeURIComponent(expireMatch[1]);
      const existing = this.orders.get(orderId);
      if (existing) {
        existing.transactionStatus = "expire";
      }

      this.recordCall(method, pathname, orderId, true, body, 200);
      sendJson(res, 200, {
        status_code: "407",
        status_message: "Success, transaction is expired",
        order_id: orderId,
        transaction_status: "expire",
      });
      return;
    }

    const refundMatch = pathname.match(/^\/v2\/([^/]+)\/refund$/);
    if (method === "POST" && refundMatch) {
      const orderId = decodeURIComponent(refundMatch[1]);

      if (this.refundMode === "acquirer_rejected") {
        this.recordCall(method, pathname, orderId, true, body, 412);
        sendJson(res, 412, {
          status_code: "412",
          status_message:
            "Merchant cannot modify the status of the transaction / QRIS refund unsupported",
          order_id: orderId,
        });
        return;
      }

      const existing = this.orders.get(orderId);
      if (existing) {
        existing.transactionStatus = "refund";
      }

      const refundKey =
        typeof body?.refund_key === "string"
          ? body.refund_key
          : `refund-${orderId}`;
      this.recordCall(method, pathname, orderId, true, body, 200);
      sendJson(res, 200, {
        status_code: "200",
        status_message: "Success, refund request is approved",
        order_id: orderId,
        refund_key: refundKey,
        transaction_status: "refund",
      });
      return;
    }

    const statusMatch = pathname.match(/^\/v2\/([^/]+)\/status$/);
    if (method === "GET" && statusMatch) {
      const orderId = decodeURIComponent(statusMatch[1]);
      const existing = this.orders.get(orderId);
      const transactionStatus = existing?.transactionStatus ?? "pending";
      const grossAmount = existing?.grossAmount ?? "0.00";

      this.recordCall(method, pathname, orderId, true, body, 200);
      sendJson(res, 200, {
        status_code: transactionStatus === "expire" ? "407" : "200",
        status_message: "Success, transaction found",
        order_id: orderId,
        gross_amount: grossAmount,
        currency: "IDR",
        payment_type: "qris",
        transaction_status: transactionStatus,
        fraud_status: "accept",
      });
      return;
    }

    this.recordCall(method, pathname, null, true, body, 404);
    sendJson(res, 404, {
      status_code: "404",
      status_message: `Unmatched mock endpoint: ${method} ${pathname}`,
    });
  }

  private recordCall(
    method: string,
    path: string,
    orderId: string | null,
    authorizationValid: boolean,
    body: Record<string, unknown> | null,
    statusCode: number,
  ): void {
    this.calls.push({
      method,
      path,
      orderId,
      authorizationValid,
      body,
      statusCode,
      timestamp: new Date().toISOString(),
    });
  }
}
