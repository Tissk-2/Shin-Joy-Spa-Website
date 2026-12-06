import type { HttpExceptionResponse } from "@inertiajs/core";

export type MutationFailureKind =
  | "rateLimit"
  | "sessionExpired"
  | "network"
  | "server";

export function classifyHttpFailure(
  response: Pick<HttpExceptionResponse, "status"> | { status?: number },
): MutationFailureKind {
  if (response.status === 429) return "rateLimit";
  if (response.status === 419 || response.status === 401) {
    return "sessionExpired";
  }
  return "server";
}

export function onUnexpectedVisitFailure(
  handler: (kind: MutationFailureKind) => void,
): {
  onHttpException: (response: HttpExceptionResponse) => false;
  onNetworkError: (error: Error) => false;
} {
  return {
    onHttpException: (response) => {
      handler(classifyHttpFailure(response));
      return false;
    },
    onNetworkError: () => {
      handler("network");
      return false;
    },
  };
}
