import { z } from "zod";

export const companyReceiverFormSchema = z.object({
  name: z
    .string()
    .trim()
    .min(1, "Escribe el nombre de la persona.")
    .max(255, "El nombre no puede superar los 255 caracteres."),
});

export type CompanyReceiverFormValues = z.infer<typeof companyReceiverFormSchema>;
