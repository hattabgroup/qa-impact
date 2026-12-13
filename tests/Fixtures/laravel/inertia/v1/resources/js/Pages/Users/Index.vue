<script setup>
import Avatar from '@/Components/Avatar.vue';

defineProps({ users: Array });
</script>

<template>
    <Avatar v-for="user in users" :key="user.id" :user="user" />
</template>
