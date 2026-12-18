<script setup lang="ts">
import { Form } from "@inertiajs/vue3";
import { useTemplateRef } from "vue";
import { Button } from "@/components/ui/button";
import {
    Dialog,
    DialogHeader,
    DialogTrigger,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogClose,
    DialogTitle,
} from "@/components/ui/dialog";
import {
    Field,
    FieldError,
    FieldGroup,
    FieldLabel,
} from "@/components/ui/field";
import { Input } from "@/components/ui/input";

const passwordInput = useTemplateRef("passwordInput");
</script>

<template>
    <div class="space-y-6">
        <div
            class="space-y-4 rounded-md border border-red-100 bg-red-50 p-4 dark:border-red-200/10 dark:bg-red-700/10"
        >
            <div class="relative space-y-0.5 text-red-600 dark:text-red-100">
                <p class="font-medium">Warning</p>
                <p class="text-sm">
                    Please proceed with caution, this cannot be undone.
                </p>
            </div>
            <Dialog>
                <DialogTrigger as-child>
                    <Button variant="destructive" data-test="delete-user-button"
                        >Delete account</Button
                    >
                </DialogTrigger>
                <DialogContent>
                    <Form
                        method="delete"
                        :action="route('profile.destroy')"
                        reset-on-success
                        @error="() => passwordInput?.$el?.focus()"
                        :options="{
                            preserveScroll: true,
                        }"
                        class="space-y-6"
                        v-slot="{ errors, processing, reset, clearErrors }"
                    >
                        <DialogHeader class="space-y-3">
                            <DialogTitle
                                >Are you sure you want to delete your
                                account?</DialogTitle
                            >
                            <DialogDescription>
                                Once your account is deleted, all of its
                                resources and data will also be permanently
                                deleted. Please enter your password to confirm
                                you would like to permanently delete your
                                account.
                            </DialogDescription>
                        </DialogHeader>

                        <FieldGroup class="grid gap-2">
                            <Field
                                :data-invalid="
                                    errors.hasOwnProperty('password')
                                "
                            >
                                <FieldLabel for="password" class="sr-only"
                                    >Password</FieldLabel
                                >
                                <Input
                                    ref="passwordInput"
                                    name="password"
                                    id="password"
                                    type="password"
                                    autocomplete="current-password"
                                    @update:modelValue="
                                        () => clearErrors('password')
                                    "
                                />
                                <FieldError v-if="errors.password">{{
                                    errors.password
                                }}</FieldError>
                            </Field>
                        </FieldGroup>

                        <DialogFooter class="gap-2">
                            <DialogClose as-child>
                                <Button
                                    variant="secondary"
                                    @click="
                                        () => {
                                            clearErrors();
                                            reset();
                                        }
                                    "
                                >
                                    Cancel
                                </Button>
                            </DialogClose>

                            <Button
                                type="submit"
                                variant="destructive"
                                :disabled="processing"
                                data-test="confirm-delete-user-button"
                            >
                                Delete account
                            </Button>
                        </DialogFooter>
                    </Form>
                </DialogContent>
            </Dialog>
        </div>
    </div>
</template>

<style scoped></style>
