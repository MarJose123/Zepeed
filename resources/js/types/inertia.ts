import type { Auth, UserAppearance } from "@/types/auth";
import type { Provider } from "@/types/provider";

export type AppSharedPageProps = {
    name: string;
    auth: Auth;
    appearance: UserAppearance;
    speedtest: Provider[];
    github_star_url: string | null;
    [key: string]: unknown;
};
