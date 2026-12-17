import { cookies } from "next/headers";

async function proxy(req: Request) {
  const token = (await cookies()).get("superadmin_token")?.value;
  if (!token)
    return Response.json({ message: "Sign in again." }, { status: 401 });
  const base = (
    process.env.NEXT_PUBLIC_BACKEND_URL || "https://api.bookalook.in"
  ).replace(/\/$/, "");
  try {
    const res = await fetch(
      base + "/api/superadmin/notice-center" + new URL(req.url).search,
      {
        method: req.method,
        headers: {
          Authorization: "Bearer " + token,
          Accept: "application/json",
          "Content-Type": "application/json",
        },
        body:
          req.method === "POST" ? JSON.stringify(await req.json()) : undefined,
        cache: "no-store",
      },
    );
    return Response.json(await res.json(), { status: res.status });
  } catch {
    return Response.json(
      { message: "Notification service unavailable." },
      { status: 502 },
    );
  }
}
export { proxy as GET, proxy as POST };
