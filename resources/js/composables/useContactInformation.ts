import { computed } from "vue";
import { useLanguage } from "@/composables/useLanguage";
import { resolveContactInformation } from "@/lib/contactInformation";

export function useContactInformation() {
  const { language } = useLanguage();

  const contactInformation = computed(() =>
    resolveContactInformation(language.value),
  );

  return contactInformation;
}
