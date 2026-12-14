<template>
    <div>
        <a-button type="primary" @click="save">Save</a-button>
        <a-tag color="green">Legacy</a-tag>
    </div>
</template>

<script setup>
// A hub module version published before wave A5: Ant Design tags and an `ant-design-vue` import.
import { message } from 'ant-design-vue'
import { SaveOutlined } from '@ant-design/icons-vue'

const save = () => message.success('saved')
defineExpose({ SaveOutlined })
</script>
